<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\CarePlan as CarePlanApi;
use App\Classes\eHealth\Api\CarePlanActivity as CarePlanActivityApi;
use App\Contracts\SignatureProvider;
use App\Dto\CarePlanActivity\Model as CarePlanActivityData;
use App\Enums\JobStatus;
use App\Livewire\CarePlan\Activity\CarePlanActivityDeletion;
use App\Livewire\CarePlan\Activity\CarePlanActivitySubmission;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Livewire\CarePlan\CarePlanShow;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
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

class CarePlanActivityDraftTest extends TestCase
{
    use BuildsCarePlanResponses;
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    /**
     * Medical program of the draft.
     */
    protected const string PROGRAM = '1318eabc-1a1a-42f6-8450-61e11c19eede';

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
        Cache::put(MedicalProgramDictionary::KEY, []);
        Cache::put(MedicalProgramDictionary::KEY . ':fresh', true);

        app()->setLocale('uk');
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
        Bus::fake();
        $this->withoutVite();
        $this->mockBasicDictionaries();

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
        $this->activity = $this->addDraft();
    }

    public function test_draft_is_qualified_signed_as_stored_and_followed_until_the_job_is_finished(): void
    {
        $this->answer();

        $this->signDraft()
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertRedirect(route('care-plans.activities.show', [$this->legalEntity, $this->carePlan->id, $this->activity->id]));

        $expected = $this->expectedContent();
        $this->assertEquals($expected, $this->signedContent);
        $this->assertFalse($this->signedContent['detail']['do_not_perform']);
        $program = $expected['detail']['program'];
        unset($expected['id'], $expected['detail']['program']);
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/activities/prequalify')
            && $request->data() == ['activity' => $expected, 'programs' => [$program]]);
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/activities')
            && $request->method() === 'POST'
            && $request->data() === ['signed_data' => 'base64-signed-payload', 'signed_data_encoding' => 'base64']);
        $this->assertSame('draft', $this->activity->fresh()->status);
        $this->assertFalse($this->isChangeable());
        $this->assertSame(JobStatus::PENDING->value, $this->activity->ehealthLinks()->sole()->status);
    }

    public function test_activity_created_at_once_is_stored_along_with_the_activated_care_plan(): void
    {
        $this->carePlan->update(['status' => 'new']);
        $this->answer(create: Http::response(['data' => $this->activityResponseData($this->resource())], 201));

        $this->signDraft()
            ->assertNoRedirect()
            ->assertDispatched('care-plan-activity-updated')
            ->assertSee(__('care-plan.activity_signed'));

        $this->assertSame('scheduled', $this->activity->fresh()->status);
        $this->assertSame('active', $this->carePlan->fresh()->status);
    }

    public function test_draft_the_program_does_not_cover_is_not_signed(): void
    {
        $this->answer(qualification: ['status' => 'INVALID', 'rejection_reason' => 'Діагноз не входить до програми']);

        $this->openSigning()
            ->assertSet('showSignatureModal', false)
            ->assertSee('Діагноз не входить до програми');
    }

    public function test_failed_or_malformed_qualification_does_not_open_the_signature_modal(): void
    {
        $this->answer(qualification: ['status' => 'UNKNOWN']);
        $this->openSigning()->assertSet('showSignatureModal', false)->assertSee(__('care-plan.unexpected_error'));

        $this->answer(qualification: Http::response(['error' => ['type' => 'forbidden', 'message' => 'Forbidden']], 403));
        $this->openSigning()->assertSet('showSignatureModal', false);
    }

    public function test_draft_without_a_program_is_not_qualified(): void
    {
        $this->activity->programIdentifier()->dissociate()->save();
        $this->answer();

        $this->openSigning()->assertSet('showSignatureModal', true);

        Http::assertNothingSent();
    }

    public function test_incomplete_draft_is_not_signed(): void
    {
        $this->activity->productReferenceIdentifier()->dissociate()->save();
        $this->answer();

        $this->openSigning()->assertSet('showSignatureModal', false)->assertSee(__('care-plan.activity_draft_incomplete'));

        Http::assertNothingSent();
    }

    public function test_whole_number_of_devices_is_sent_as_an_integer_and_a_fractional_one_is_rejected(): void
    {
        $this->activity->update(['kind' => 'device_request']);
        $this->answer();

        $this->activity->quantityQuantity->update(['value' => 1.5]);
        $this->openSigning()->assertSet('showSignatureModal', false)->assertSee(__('care-plan.activity_draft_incomplete'));

        $this->activity->quantityQuantity->update(['value' => 2]);
        $this->signDraft();
        $this->assertSame(2, $this->signedContent['detail']['quantity']['value']);
    }

    public function test_rejected_activity_stays_a_draft_and_can_be_signed_again(): void
    {
        $this->answer(create: Http::response(['error' => ['type' => 'request_conflict', 'message' => 'Conflict']], 409));

        $this->signDraft()->assertNoRedirect()->assertDispatched('care-plan-activity-updated');

        $this->assertSame('draft', $this->activity->fresh()->status);
        $this->assertSame(JobStatus::FAILED->value, $this->activity->ehealthLinks()->sole()->status);
        $this->assertTrue($this->isChangeable());
    }

    public function test_missing_key_keeps_the_signature_modal_open(): void
    {
        $this->answer();

        $this->openSigning()
            ->call('sign')
            ->assertHasErrors(['form.knedp', 'form.keyContainer', 'form.password'])
            ->assertSet('showSignatureModal', true);
    }

    public function test_draft_is_deleted_after_a_confirmation(): void
    {
        $this->deleteDraft()
            ->assertSet('showDeletionModal', false)
            ->assertDispatched('care-plan-activity-updated')
            ->assertSee(__('care-plan.activity_deleted'));

        $this->assertModelMissing($this->activity);
        $this->assertModelMissing($this->activity->quantityQuantity);
    }

    public function test_draft_with_a_request_based_on_it_is_not_deleted(): void
    {
        MedicationRequestRequest::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'employee_id' => $this->employee->id,
            'status' => 'draft',
            'intent_id' => Coding::firstOrCreate(['code' => 'order', 'system' => 'http://hl7.org/fhir/request-intent'])->id,
            'based_on_id' => Identifier::create(['value' => $this->activity->uuid])->id,
            'medication_id' => 'INN-101',
            'medication_qty' => 10,
            'source' => MedicationRequestRequest::SOURCE_LOCAL,
        ]);

        $this->deleteDraft()->assertSee(__('care-plan.activity_delete_has_referrals'));

        $this->assertModelExists($this->activity);
    }

    /**
     * States in which the draft can no longer be changed.
     *
     * @return array<string, array{0: string}>
     */
    public static function unchangeableStates(): array
    {
        return [
            'signed' => ['signed'],
            'being submitted' => ['submitted'],
            'another care plan' => ['foreign'],
            'no write approval' => ['unapproved'],
            'closed care plan' => ['closed'],
        ];
    }

    #[DataProvider('unchangeableStates')]
    public function test_unavailable_draft_is_neither_signed_nor_deleted(string $state): void
    {
        $this->answer();
        $carePlan = $this->carePlan;

        match ($state) {
            'signed' => $this->activity->update(['status' => 'scheduled']),
            'submitted' => Repository::carePlan()->beginSubmission($this->activity, ['status' => 'scheduled']),
            'foreign' => $this->carePlan = $this->createFhirCarePlan([
                'person_id' => $this->person->id,
                'author_id' => $this->employee->id,
                'legal_entity_id' => $this->legalEntity->id,
                'status' => 'active',
            ]),
            'unapproved' => $carePlan->approvals()->delete(),
            'closed' => $carePlan->update(['status' => 'completed']),
        };

        $this->openSigning()->assertSet('showSignatureModal', false)->assertSee(__('care-plan.activity_draft_unavailable'));
        $this->deleteDraft()->assertSee(__('care-plan.activity_draft_unavailable'));

        $this->assertModelExists($this->activity);
        Http::assertNothingSent();
    }

    public function test_pages_open_the_components_by_events(): void
    {
        $sign = "\$dispatch('sign-care-plan-activity', { activityId: {$this->activity->id} })";

        Livewire::test(CarePlanShow::class, ['carePlan' => $this->carePlan])
            ->assertSeeHtml($sign)
            ->assertSeeHtml("\$dispatch('delete-care-plan-activity', { activityId: {$this->activity->id} })")
            ->assertSeeLivewire(CarePlanActivitySubmission::class)
            ->assertSeeLivewire(CarePlanActivityDeletion::class);
        Livewire::test(CarePlanActivityShow::class, ['carePlan' => $this->carePlan, 'activity' => $this->activity])
            ->assertSeeHtml($sign)
            ->assertSeeLivewire(CarePlanActivitySubmission::class);
    }

    public function test_selected_activity_cannot_be_replaced_in_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(CarePlanActivitySubmission::class, ['carePlanId' => $this->carePlan->id])->set('activityId', 1);
    }

    protected function isChangeable(): bool
    {
        return CarePlanActivity::draftFor($this->user, $this->legalEntity)->whereKey($this->activity->id)->exists();
    }

    protected function openSigning(): Testable
    {
        return Livewire::test(CarePlanActivitySubmission::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('sign-care-plan-activity', activityId: $this->activity->id);
    }

    protected function signDraft(): Testable
    {
        return $this->openSigning()
            ->assertSet('showSignatureModal', true)
            ->set('form.knedp', 'provider')
            ->call('sign', base64_encode('container'), 'secret');
    }

    protected function deleteDraft(): Testable
    {
        return Livewire::test(CarePlanActivityDeletion::class, ['carePlanId' => $this->carePlan->id])
            ->dispatch('delete-care-plan-activity', activityId: $this->activity->id)
            ->assertSet('showDeletionModal', true)
            ->call('delete');
    }

    /**
     * Store a draft with every attribute of the create payload.
     *
     * @return CarePlanActivity
     */
    protected function addDraft(): CarePlanActivity
    {
        $data = objectMapper()->map($this->activityDetails($this->resource()), CarePlanActivityData::class);
        $data->status = 'draft';

        return Repository::carePlanActivity()->save($data, new CarePlanActivity([
            'care_plan_id' => $this->carePlan->id,
            'author_id' => $this->employee->id,
        ]));
    }

    /**
     * Synthetic activity of the care plan with a medical program, a location and a performer.
     *
     * @return array
     */
    protected function resource(): array
    {
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/activity.json')), true, flags: JSON_THROW_ON_ERROR);
        $resource['carePlan'] = $this->carePlanReference('care_plan', $this->carePlan->uuid);
        $resource['detail']['description'] = 'Опис призначення';
        $resource['detail']['program'] = $this->carePlanReference('medical_program', self::PROGRAM);
        $resource['detail']['location'] = $this->carePlanReference('division', '2f0c2f1e-9b3c-4f43-9a0c-0d6f0f1b7a11');
        $resource['detail']['performer'] = $this->carePlanReference('employee', '47ee824a-eb47-48ef-8d30-1109e3c89f0c');

        return $resource;
    }

    /**
     * Content eHealth creates the draft from.
     *
     * @return array
     */
    protected function expectedContent(): array
    {
        $resource = $this->activityResponseData($this->resource());
        $content = array_intersect_key($resource, array_flip(['id', 'author', 'care_plan', 'detail']));
        unset($content['detail']['remaining_quantity'], $content['detail']['remaining_quantity_type']);
        unset($content['detail']['quantity']['unit'], $content['detail']['daily_amount']['unit'], $content['detail']['reason_code'][0]['text']);
        $content['detail']['scheduled_period'] = ['start' => '2026-10-19T10:20:30Z', 'end' => '2026-11-01T21:59:59Z'];

        return $content;
    }

    protected function answer(mixed $create = null, mixed $qualification = null): void
    {
        $plan = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);

        $this->fakeEHealth([
            '*/activities/prequalify' => is_array($qualification) || $qualification === null
                ? Http::response(['data' => [[
                    'program_id' => self::PROGRAM, 'program_name' => 'Доступні ліки', 'status' => 'VALID', ...($qualification ?? []),
                ]]])
                : $qualification,
            '*/activities' => $create ?? Http::response(['data' => [
                'status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/jobs/synthetic-job']],
            ]], 202),
            '*/care_plans/*' => Http::response(['data' => $this->carePlanResponseData([
                ...$plan, 'id' => $this->carePlan->uuid, 'status' => 'active',
            ])]),
        ]);

        $factory = Http::getFacadeRoot();
        $callbacks = (fn() => $this->stubCallbacks)->call($factory);

        foreach ([CarePlanActivityApi::class, CarePlanApi::class] as $class) {
            $api = new $class($factory);
            $api->stub($callbacks);
            $this->instance($class, $api);
        }
    }
}
