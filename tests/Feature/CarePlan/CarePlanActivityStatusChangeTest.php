<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\CarePlanActivity as CarePlanActivityApi;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Contracts\SignatureProvider;
use App\Enums\JobStatus;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\CarePlan\Activity\CarePlanActivityCancellation;
use App\Livewire\CarePlan\Activity\CarePlanActivityCompletion;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Livewire\CarePlan\CarePlanShow;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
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

class CarePlanActivityStatusChangeTest extends TestCase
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

    protected CarePlanActivity $activity;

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
            'eHealth/care_plan_activity_cancel_reasons' => ['typo' => 'Помилка в даних'],
            'eHealth/care_plan_activity_complete_reasons' => ['success' => 'Мети досягнуто'],
            'eHealth/care_plan_activity_outcomes' => ['improved' => 'Стан покращився'],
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
        $this->activity = $this->addActivity('service_request');
    }

    public function test_cancellation_signs_the_remote_activity_with_the_reason_and_follows_the_job(): void
    {
        $resource = $this->resource(['undocumented' => ['kept' => false]]);
        $this->answer($resource);

        $this->cancel()
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('care-plan-activity-updated')
            ->assertSee(__('care-plan.submission_pending'));

        $reason = ['coding' => [['system' => 'eHealth/care_plan_activity_cancel_reasons', 'code' => 'typo']]];
        $expected = $resource;
        $expected['detail']['status_reason'] = $reason;
        $this->assertEquals($expected, $this->signedContent);
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/cancel')
            && $request->data() === ['signed_data' => 'base64-signed-payload', 'signed_data_encoding' => 'base64']);
        $this->assertSame('scheduled', $this->activity->fresh()->status);

        $expected['detail']['status'] = 'cancelled';
        $this->processJob($expected);

        $this->assertSame('cancelled', $this->activity->fresh()->status);
        $this->assertSame('typo', $this->activity->fresh()->statusReasonConcept->coding->first()->code);
    }

    public function test_completion_is_sent_unsigned_with_the_outcome_and_follows_the_job(): void
    {
        $this->answer($this->resource());

        $this->complete()
            ->assertHasNoErrors()
            ->assertSet('showCompletionModal', false)
            ->assertSee(__('care-plan.submission_pending'));

        $outcomes = [['coding' => [['system' => 'eHealth/care_plan_activity_outcomes', 'code' => 'improved']]]];
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/complete')
            && $request->data() === [
                'detail' => ['status_reason' => [
                    'coding' => [['system' => 'eHealth/care_plan_activity_complete_reasons', 'code' => 'success']],
                ]],
                'outcome_codeable_concept' => $outcomes,
            ]);
        $this->assertSame([], $this->signedContent);

        $this->processJob($this->resource(['outcome_codeable_concept' => $outcomes], 'completed'));

        $this->assertSame('completed', $this->activity->fresh()->status);
        $this->assertSame('improved', $this->activity->fresh()->outcomeConcepts->first()->coding->first()->code);
    }

    public function test_change_confirmed_at_once_is_stored(): void
    {
        $this->answer($this->resource(), Http::response(['data' => $this->resource(status: 'completed')], 201));

        $this->complete()
            ->assertSee(__('care-plan.activity_completed'))
            ->assertDispatched('care-plan-activity-updated');

        $this->assertSame('completed', $this->activity->fresh()->status);
    }

    public function test_activity_already_closed_in_ehealth_is_stored_and_not_signed(): void
    {
        $this->answer($this->resource(status: 'completed'));

        $this->cancel()->assertSee(__('care-plan.activity_status_change_unavailable'));

        $this->assertSame([], $this->signedContent);
        $this->assertSame('completed', $this->activity->fresh()->status);
        $this->assertNoActionSent();
    }

    public function test_malformed_or_foreign_activity_is_not_signed(): void
    {
        $this->answer(['id' => $this->activity->uuid]);
        $this->cancel()->assertSee(__('care-plan.unexpected_error'));

        $this->answer($this->resource(['id' => (string) Str::uuid()]));
        $this->cancel()->assertSee(__('care-plan.unexpected_error'));

        $this->assertSame([], $this->signedContent);
        $this->assertNoActionSent();
    }

    public function test_activity_ehealth_does_not_return_is_not_signed(): void
    {
        $this->answer($this->resource(), details: Http::response(['error' => ['type' => 'not_found', 'message' => 'Not found']], 404));

        $this->cancel()->assertSet('showSignatureModal', true);

        $this->assertSame([], $this->signedContent);
        $this->assertNoActionSent();
    }

    public function test_rejected_change_shows_the_error_and_can_be_repeated(): void
    {
        $this->answer($this->resource(), Http::response(['error' => ['type' => 'request_conflict', 'message' => 'Conflict']], 409));

        $this->complete()->assertDispatched('care-plan-activity-updated');

        $this->assertSame('scheduled', $this->activity->fresh()->status);
        $this->assertSame(JobStatus::FAILED->value, $this->activity->ehealthLinks()->sole()->status);
        $this->assertTrue($this->isClosable());
    }

    public function test_reason_and_outcome_have_to_be_selected_from_the_dictionaries(): void
    {
        $this->answer($this->resource());

        $this->cancel('')->assertHasErrors('form.statusReason');
        $this->complete('typo', 'unknown')->assertHasErrors(['form.statusReason', 'form.outcome']);
        $this->complete(outcome: '')->assertHasErrors('form.outcome');
        $this->assertNoActionSent();
    }

    public function test_missing_key_keeps_the_signature_modal_open(): void
    {
        Livewire::test(CarePlanActivityCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->call('open', $this->activity->id)
            ->set('form.statusReason', 'typo')
            ->call('sign')
            ->assertHasErrors(['form.knedp', 'form.keyContainer', 'form.password'])
            ->assertSet('showSignatureModal', true);
    }

    /**
     * Kinds of activities with statuses of the requests based on them and whether the request keeps the activity open.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function requestStatuses(): array
    {
        return [
            'new prescription request' => ['medication_request', 'NEW', true],
            'active prescription' => ['medication_request', 'active', true],
            'completed prescription' => ['medication_request', 'COMPLETED', false],
            'rejected prescription' => ['medication_request', 'rejected', false],
            'service request in progress' => ['service_request', 'in_progress', true],
            'recalled service request' => ['service_request', 'recalled', false],
            'active device request' => ['device_request', 'active', true],
            'device request entered in error' => ['device_request', 'entered-in-error', false],
        ];
    }

    #[DataProvider('requestStatuses')]
    public function test_activity_with_an_open_request_cannot_be_closed(string $kind, string $status, bool $isOpen): void
    {
        $activity = $this->addActivity($kind);
        $this->addRequest($activity, $status);

        $cancellation = Livewire::test(CarePlanActivityCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('cancel-care-plan-activity', activityId: $activity->id)
            ->assertSet('showSignatureModal', !$isOpen);
        $completion = Livewire::test(CarePlanActivityCompletion::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('complete-care-plan-activity', activityId: $activity->id)
            ->assertSet('showCompletionModal', !$isOpen);

        if ($isOpen) {
            $cancellation->assertSee(__('care-plan.activity_has_open_requests.' . $kind));
            $completion->assertSee(__('care-plan.activity_has_open_requests.' . $kind));
        }
    }

    public function test_request_issued_while_the_modal_is_open_stops_the_change(): void
    {
        $this->answer($this->resource());

        $completion = Livewire::test(CarePlanActivityCompletion::class, ['carePlanId' => $this->carePlan->id])
            ->call('open', $this->activity->id)
            ->set('form.statusReason', 'success')
            ->set('form.outcome', 'improved');
        $this->addRequest($this->activity, 'active');

        $completion->call('complete')->assertSee(__('care-plan.activity_has_open_requests.service_request'));
        $this->assertNoActionSent();
    }

    #[DataProvider('unavailableStatuses')]
    public function test_only_a_signed_open_activity_can_be_closed(string $status): void
    {
        $this->activity->update(['status' => $status]);

        $this->assertUnavailable();
    }

    /**
     * Statuses an activity can not be closed in.
     *
     * @return list<array{0: string}>
     */
    public static function unavailableStatuses(): array
    {
        return [['draft'], ['cancelled'], ['completed']];
    }

    public function test_activity_of_a_closed_care_plan_cannot_be_closed(): void
    {
        $this->carePlan->update(['status' => 'completed']);

        $this->assertUnavailable();
    }

    public function test_activity_waiting_for_ehealth_cannot_be_closed_again(): void
    {
        $this->answer($this->resource());
        $this->complete();

        $this->assertFalse($this->isClosable());
        Livewire::test(CarePlanActivityCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->call('open', $this->activity->id)
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('care-plan.activity_status_change_unavailable'));
    }

    public function test_change_requires_an_active_write_approval(): void
    {
        $this->carePlan->approvals()->update(['access_level' => 'read']);
        $this->assertUnavailable();

        $this->carePlan->approvals()->update(['access_level' => 'write', 'expires_at' => now()->subMinute()]);
        $this->assertUnavailable();
    }

    public function test_inpatient_care_plan_of_the_legal_entity_needs_no_approval(): void
    {
        $this->carePlan->approvals()->delete();
        $this->carePlan->termsOfServiceConcept->coding()->update(['code' => 'INPATIENT']);
        $this->assertTrue($this->isClosable());
        $this->assertTrue($this->user->can('manageActivities', $this->carePlan));

        $organization = Identifier::create(['value' => (string) Str::uuid()]);
        $this->carePlan->update(['managing_organization_id' => $organization->id]);
        $this->assertUnavailable();

        $organization->update(['value' => $this->legalEntity->uuid]);
        $this->assertTrue($this->isClosable());
    }

    public function test_activity_of_another_care_plan_cannot_be_closed(): void
    {
        $otherPlan = $this->createFhirCarePlan([
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->legalEntity->id,
            'status' => 'active',
        ]);
        $this->grantCarePlanWriteApproval($otherPlan, $this->employee);

        Livewire::test(CarePlanActivityCompletion::class, ['carePlanId' => $otherPlan->id])
            ->call('open', $this->activity->id)
            ->assertSet('showCompletionModal', false)
            ->assertSee(__('care-plan.activity_status_change_unavailable'));
    }

    public function test_pages_offer_the_available_changes(): void
    {
        $this->answer($this->resource());
        $pages = [
            [CarePlanShow::class, ['carePlan' => $this->carePlan]],
            [CarePlanActivityShow::class, ['carePlan' => $this->carePlan, 'activity' => $this->activity]],
        ];

        foreach ($pages as [$page, $parameters]) {
            Livewire::test($page, $parameters)
                ->assertSeeHtml("\$dispatch('cancel-care-plan-activity', { activityId: {$this->activity->id} })")
                ->assertSeeHtml("\$dispatch('complete-care-plan-activity', { activityId: {$this->activity->id} })");
        }

        $this->activity->update(['status' => 'completed']);

        foreach ($pages as [$page, $parameters]) {
            Livewire::test($page, $parameters)
                ->assertDontSeeHtml("\$dispatch('cancel-care-plan-activity'")
                ->assertDontSeeHtml("\$dispatch('complete-care-plan-activity'");
        }
    }

    public function test_activity_cannot_be_replaced_by_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(CarePlanActivityCompletion::class, ['carePlanId' => $this->carePlan->id])->set('activityId', 1);
    }

    /**
     * Check that neither modal opens for the activity.
     *
     * @return void
     */
    protected function assertUnavailable(): void
    {
        $this->assertFalse($this->isClosable());

        Livewire::test(CarePlanActivityCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->call('open', $this->activity->id)
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('care-plan.activity_status_change_unavailable'));
        Livewire::test(CarePlanActivityCompletion::class, ['carePlanId' => $this->carePlan->id])
            ->call('open', $this->activity->id)
            ->assertSet('showCompletionModal', false)
            ->assertSee(__('care-plan.activity_status_change_unavailable'));
    }

    protected function isClosable(): bool
    {
        return CarePlanActivity::closableBy($this->user, $this->legalEntity)->whereKey($this->activity->id)->exists();
    }

    protected function assertNoActionSent(): void
    {
        Http::assertNotSent(static fn(Request $request): bool => str_contains($request->url(), '/actions/'));
    }

    protected function cancel(string $reason = 'typo'): Testable
    {
        return Livewire::test(CarePlanActivityCancellation::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('cancel-care-plan-activity', activityId: $this->activity->id)
            ->assertSet('showSignatureModal', true)
            ->set('form.statusReason', $reason)
            ->set('form.knedp', 'provider')
            ->call('sign', base64_encode('container'), 'secret');
    }

    protected function complete(string $reason = 'success', string $outcome = 'improved'): Testable
    {
        return Livewire::test(CarePlanActivityCompletion::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('complete-care-plan-activity', activityId: $this->activity->id)
            ->assertSet('showCompletionModal', true)
            ->set('form.statusReason', $reason)
            ->set('form.outcome', $outcome)
            ->call('complete');
    }

    protected function addActivity(string $kind): CarePlanActivity
    {
        return $this->createFhirCarePlanActivity([
            'care_plan_id' => $this->carePlan->id,
            'author_id' => $this->employee->id,
            'status' => 'scheduled',
            'kind' => $kind,
        ]);
    }

    /**
     * Store a request of the kind of the activity based on it.
     *
     * @param  CarePlanActivity  $activity
     * @param  string  $status
     * @return void
     */
    protected function addRequest(CarePlanActivity $activity, string $status): void
    {
        $attributes = [
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'employee_id' => $this->employee->id,
            'status' => $status,
            'intent_id' => Coding::firstOrCreate(['code' => 'order', 'system' => 'http://hl7.org/fhir/request-intent'])->id,
            'based_on_id' => Identifier::create(['value' => $activity->uuid])->id,
        ];
        $priority = ['priority_id' => CodeableConcept::firstOrCreate(['text' => 'routine'])->id];

        match ($activity->resolvedKind()) {
            'medication_request' => MedicationRequestRequest::create([
                ...$attributes,
                'medication_id' => 'INN-101',
                'medication_qty' => 10,
                'source' => MedicationRequestRequest::SOURCE_LOCAL,
            ]),
            'device_request' => DeviceRequestRequest::create([
                ...$attributes, ...$priority, 'device_id' => 'device-1', 'quantity' => 1,
            ]),
            default => ServiceRequestRequest::create([
                ...$attributes, ...$priority, 'service_id' => '59300-00', 'quantity' => 1,
            ]),
        };
    }

    /**
     * Activity as eHealth keeps it.
     *
     * @param  array  $attributes
     * @param  string  $status
     * @return array<string, mixed>
     */
    protected function resource(array $attributes = [], string $status = 'scheduled'): array
    {
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/activity.json')), true, flags: JSON_THROW_ON_ERROR);
        $fixture['id'] = $this->activity->uuid;
        $fixture['detail']['status'] = $status;
        $fixture['carePlan'] = $this->carePlanReference('care_plan', $this->carePlan->uuid);

        return [...$this->activityResponseData($fixture), ...$attributes];
    }

    protected function answer(array $resource, mixed $action = null, mixed $details = null): void
    {
        $this->fakeEHealth([
            '*/actions/*' => $action ?? Http::response(['data' => [
                'status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/jobs/synthetic-job']],
            ]], 202),
            '*/activities/*' => $details ?? Http::response(['data' => $resource]),
            '*' => Http::response($this->eHealthBody([])),
        ]);

        $factory = Http::getFacadeRoot();
        $api = new CarePlanActivityApi($factory);
        $api->stub((fn() => $this->stubCallbacks)->call($factory));
        $this->instance(CarePlanActivityApi::class, $api);
    }

    protected function processJob(array $resource): void
    {
        RemoteEHealthLinksProcessing::finishSubmission(
            $this->activity->ehealthLinks()->sole(),
            ['status' => JobStatus::PROCESSED->value, 'response_data' => new CarePlanActivityDetails($resource)],
            $this->user,
            $this->legalEntity,
        );
    }
}
