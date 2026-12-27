<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\CarePlan as CarePlanApi;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Contracts\SignatureProvider;
use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\CarePlanCancellation;
use App\Livewire\CarePlan\CarePlanCompletion;
use App\Livewire\CarePlan\CarePlanShow;
use App\Models\CarePlan;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCarePlanResponses;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\TestCase;

class CarePlanStatusChangeTest extends TestCase
{
    use BuildsCarePlanResponses;
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected User $user;

    protected CarePlan $carePlan;

    /**
     * Content passed to the signature provider.
     *
     * @var array<string, mixed>
     */
    protected array $signedContent = [];

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('uk');
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
        Bus::fake();
        $this->withoutVite();
        $this->mockBasicDictionaries([
            'eHealth/care_plan_cancel_reasons' => ['typo' => 'Помилка в даних'],
            'eHealth/care_plan_complete_reasons' => ['success' => 'Мети досягнуто'],
        ]);

        $fixture = $this->compositionFixture(scopes: ['care_plan:read', 'care_plan:write']);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->user = $fixture['user'];
        $this->actingAs($this->user, 'ehealth');

        $signer = Mockery::mock(SignatureProvider::class);
        $signer->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $signer->shouldReceive('signData')->andReturnUsing(function (array $content): string {
            $this->signedContent = $content;

            return 'base64-signed-payload';
        });
        $this->instance(SignatureProvider::class, $signer);

        $this->carePlan = $this->createFhirCarePlan([
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->legalEntity->id,
            'status' => 'active',
        ]);
        $this->grantCarePlanWriteApproval($this->carePlan, $this->employee);
        $this->addActivity('completed');
    }

    public function test_cancellation_signs_the_remote_care_plan_without_activities_and_follows_the_job(): void
    {
        $resource = $this->resource(['undocumented' => ['kept' => true]]);
        $this->answer([...$resource, 'activities' => [['id' => (string) Str::uuid()]]]);

        $this->cancel()
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('care-plan-submission-status-updated')
            ->assertSee(__('care-plan.submission_pending'))
            ->assertNoRedirect();

        $reason = ['coding' => [['system' => 'eHealth/care_plan_cancel_reasons', 'code' => 'typo']]];
        $this->assertEquals([...$resource, 'status_reason' => $reason], $this->signedContent);
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/cancel')
            && $request->data() === ['signed_data' => 'base64-signed-payload', 'signed_data_encoding' => 'base64']);

        $this->assertSame('active', $this->carePlan->fresh()->status);
        $this->assertFalse($this->user->can('cancel', $this->carePlan));

        $this->processJob($this->resource(['status' => 'cancelled', 'status_reason' => $reason]));

        $this->assertSame('cancelled', $this->carePlan->fresh()->status);
    }

    public function test_completion_is_sent_unsigned_and_follows_the_job(): void
    {
        $this->answer($this->resource());

        $this->complete()
            ->assertHasNoErrors()
            ->assertSet('showCompletionModal', false)
            ->assertSee(__('care-plan.submission_pending'));

        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/complete')
            && $request->data() === ['status_reason' => [
                'coding' => [['system' => 'eHealth/care_plan_complete_reasons', 'code' => 'success']],
            ]]);
        $this->assertSame([], $this->signedContent);

        $this->processJob($this->resource(['status' => 'completed']));

        $this->assertSame('completed', $this->carePlan->fresh()->status);
    }

    public function test_change_confirmed_at_once_is_stored_and_opens_the_care_plans_of_the_patient(): void
    {
        $this->answer($this->resource(), Http::response(['data' => $this->resource(['status' => 'completed'])], 201));

        $this->complete()->assertRedirect(route('persons.care-plans', [$this->legalEntity, $this->person->id]));

        $this->assertSame('completed', $this->carePlan->fresh()->status);
    }

    public function test_care_plan_already_closed_in_ehealth_is_stored_and_not_signed(): void
    {
        $this->answer($this->resource(['status' => 'cancelled']));

        $this->cancel()->assertSee(__('care-plan.status_change_unavailable'));

        $this->assertSame([], $this->signedContent);
        $this->assertSame('cancelled', $this->carePlan->fresh()->status);
        $this->assertNoActionSent();
    }

    public function test_malformed_care_plan_is_not_signed(): void
    {
        $this->answer(['id' => $this->carePlan->uuid]);

        $this->cancel()->assertSee(__('care-plan.unexpected_error'));

        $this->assertSame([], $this->signedContent);
        $this->assertNoActionSent();
    }

    public function test_rejected_change_shows_the_error_and_can_be_repeated(): void
    {
        $this->answer($this->resource(), Http::response(['error' => ['type' => 'request_conflict', 'message' => 'Conflict']], 409));

        $this->complete()->assertDispatched('care-plan-submission-status-updated')->assertNoRedirect();

        $this->assertSame('active', $this->carePlan->fresh()->status);
        $this->assertSame(JobStatus::FAILED->value, $this->carePlan->ehealthLinks()->sole()->status);
        $this->assertTrue($this->user->can('complete', $this->carePlan));
    }

    public function test_reason_has_to_be_selected_from_the_dictionary(): void
    {
        $this->answer($this->resource());

        $this->cancel('')->assertHasErrors('form.statusReason');
        $this->complete('typo')->assertHasErrors('form.statusReason');
        $this->assertNoActionSent();
    }

    public function test_missing_key_keeps_the_signature_modal_open(): void
    {
        Livewire::test(CarePlanCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->call('open')
            ->set('form.statusReason', 'typo')
            ->call('sign')
            ->assertHasErrors(['form.knedp', 'form.keyContainer', 'form.password'])
            ->assertSet('showSignatureModal', true);
    }

    /**
     * Statuses of the activities and whether the care plan can be cancelled and completed with them.
     *
     * @return array<string, array{0: list<string>, 1: bool, 2: bool}>
     */
    public static function activityStatuses(): array
    {
        return [
            'no activities' => [[], true, false],
            'draft' => [['completed', 'draft'], false, false],
            'scheduled' => [['completed', 'scheduled'], false, false],
            'in progress' => [['completed', 'in-progress'], false, false],
            'status of a job' => [['processed'], false, false],
            'only cancelled' => [['cancelled'], true, false],
            'completed and cancelled' => [['completed', 'cancelled'], true, true],
        ];
    }

    #[DataProvider('activityStatuses')]
    public function test_change_requires_finished_activities(array $statuses, bool $isCancellable, bool $isCompletable): void
    {
        $this->carePlan->activities()->delete();
        array_map($this->addActivity(...), $statuses);

        $this->assertSame($isCancellable, $this->user->can('cancel', $this->carePlan));
        $this->assertSame($isCompletable, $this->user->can('complete', $this->carePlan));
    }

    #[DataProvider('closedStatuses')]
    public function test_only_a_signed_open_care_plan_can_be_changed(string $status): void
    {
        $this->carePlan->update(['status' => $status]);

        $this->assertUnavailable(isCompletable: false);
    }

    /**
     * Statuses a care plan can be neither cancelled nor completed in.
     *
     * @return list<array{0: string}>
     */
    public static function closedStatuses(): array
    {
        return [['draft'], ['cancelled'], ['completed'], ['terminated']];
    }

    public function test_care_plan_of_another_author_can_be_completed_but_not_cancelled(): void
    {
        $this->carePlan->authorReference->update(['value' => (string) Str::uuid()]);

        $this->assertUnavailable(isCompletable: true);
    }

    public function test_change_requires_an_active_write_approval(): void
    {
        $this->carePlan->approvals()->update(['access_level' => 'read']);
        $this->assertUnavailable(isCompletable: false);

        $this->carePlan->approvals()->update(['access_level' => 'write', 'expires_at' => now()->subMinute()]);
        $this->assertUnavailable(isCompletable: false);
    }

    public function test_page_offers_the_available_changes(): void
    {
        $this->answer($this->resource());

        Livewire::test(CarePlanShow::class, ['carePlan' => $this->carePlan])
            ->assertSeeHtml("\$dispatch('cancel-care-plan')")
            ->assertSeeHtml("\$dispatch('complete-care-plan')");

        $this->carePlan->activities()->update(['status' => 'scheduled']);

        Livewire::test(CarePlanShow::class, ['carePlan' => $this->carePlan->fresh()])
            ->assertDontSeeHtml("\$dispatch('cancel-care-plan')")
            ->assertDontSeeHtml("\$dispatch('complete-care-plan')");
    }

    public function test_care_plan_cannot_be_replaced_by_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(CarePlanCompletion::class, ['carePlanId' => $this->carePlan->id])->set('carePlanId', 1);
    }

    /**
     * Check that the policy denies the change and that the action called anyway sends nothing.
     *
     * @param  bool  $isCompletable
     * @return void
     */
    protected function assertUnavailable(bool $isCompletable): void
    {
        $this->answer($this->resource());

        $this->assertFalse($this->user->can('cancel', $this->carePlan));
        $this->cancel()->assertSee(__('care-plan.status_change_unavailable'));

        $this->assertSame($isCompletable, $this->user->can('complete', $this->carePlan));
        if (!$isCompletable) {
            $this->complete()->assertSee(__('care-plan.status_change_unavailable'));
        }

        $this->assertNoActionSent();
    }

    protected function assertNoActionSent(): void
    {
        Http::assertNotSent(static fn(Request $request): bool => str_contains($request->url(), '/actions/'));
    }

    protected function cancel(string $reason = 'typo'): Testable
    {
        return Livewire::test(CarePlanCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('cancel-care-plan')
            ->assertSet('showSignatureModal', true)
            ->set('form.statusReason', $reason)
            ->set('form.knedp', 'provider')
            ->call('sign', base64_encode('container'), 'secret');
    }

    protected function complete(string $reason = 'success'): Testable
    {
        return Livewire::test(CarePlanCompletion::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('complete-care-plan')
            ->assertSet('showCompletionModal', true)
            ->set('form.statusReason', $reason)
            ->call('complete');
    }

    protected function addActivity(string $status): void
    {
        $this->createFhirCarePlanActivity([
            'care_plan_id' => $this->carePlan->id, 'author_id' => $this->employee->id, 'status' => $status,
        ]);
    }

    /**
     * Care plan as eHealth keeps it.
     *
     * @param  array  $attributes
     * @return array<string, mixed>
     */
    protected function resource(array $attributes = []): array
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);

        return [
            ...$this->carePlanResponseData($fixture),
            'id' => $this->carePlan->uuid,
            'status' => CarePlanStatus::ACTIVE->value,
            'author' => $this->carePlanReference('employee', $this->employee->uuid),
            ...$attributes,
        ];
    }

    protected function answer(array $resource, mixed $action = null): void
    {
        $this->fakeEHealth([
            '*/actions/*' => $action ?? Http::response(['data' => [
                'status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/jobs/synthetic-job']],
            ]], 202),
            '*/care_plans/*' => Http::response(['data' => $resource]),
            '*' => Http::response($this->eHealthBody([])),
        ]);

        $factory = Http::getFacadeRoot();
        $api = new CarePlanApi($factory);
        $api->stub((fn() => $this->stubCallbacks)->call($factory));
        $this->instance(CarePlanApi::class, $api);
    }

    protected function processJob(array $resource): void
    {
        RemoteEHealthLinksProcessing::finishSubmission(
            $this->carePlan->ehealthLinks()->sole(),
            ['status' => JobStatus::PROCESSED->value, 'response_data' => new CarePlanDetails($resource)],
            $this->user,
            $this->legalEntity,
        );
    }
}
