<?php

declare(strict_types=1);

namespace Tests\Feature\MedicationRequest;

use App\Classes\eHealth\Api\Drug as DrugApi;
use App\Classes\eHealth\Api\Patient\MedicationDispense as MedicationDispenseApi;
use App\Classes\eHealth\Api\Patient\MedicationRequest as MedicationRequestApi;
use App\Classes\eHealth\Api\Patient\MedicationRequestRequest as MedicationRequestRequestApi;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Contracts\SignatureProvider;
use App\Enums\Person\EncounterStatus;
use App\Enums\Person\MedicationRequestStatus;
use App\Http\Middleware\EnsureSingleSession;
use App\Livewire\MedicationRequest\MedicationRequestDispenses;
use App\Livewire\MedicationRequest\MedicationRequestMemo;
use App\Livewire\MedicationRequest\MedicationRequestRejection;
use App\Livewire\MedicationRequest\MedicationRequestSynchronization;
use App\Livewire\MedicationRequestRequest\EncounterMedicationRequestRequestCreate;
use App\Livewire\MedicationRequestRequest\EncounterMedicationRequestRequestEdit;
use App\Livewire\MedicationRequestRequest\MedicationRequestRequestSubmission;
use App\Livewire\MedicationRequestRequest\PatientMedicationRequestRequestCreate;
use App\Models\CarePlanActivity;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Policies\EncounterPolicy;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\DictionaryManager;
use App\Services\Dictionary\MedicationProgramPicker;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class EncounterMedicationRequestRequestTest extends TestCase
{
    use BuildsMedicationRequestResponses;
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected const string MEDICATION = '55555555-5555-4555-8555-555555555555';

    protected const string REQUEST = '11111111-1111-4111-8111-111111111111';

    protected const string PRESCRIPTION = 'aaaaaaaa-1111-4111-8111-111111111111';

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected Division $division;

    protected Encounter $encounter;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('uk');
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00+02:00'));
        $this->fakeSignatureService();
        $this->cachePrograms([]);
        $this->cacheRejectReasons();
        $this->partialMock(EncounterPolicy::class)->shouldReceive('view')->andReturn(Response::allow());

        $fixture = $this->compositionFixture(scopes: [
            'encounter:read', 'patient_summary:read', 'medication_request_request:write', 'medication_request:read',
            'care_plan:read', 'care_plan:write',
        ]);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->division = Division::forceCreate([
            'uuid' => (string) Str::uuid(), 'legal_entity_id' => $this->legalEntity->id, 'name' => 'Амбулаторія',
            'type' => 'CLINIC', 'email' => 'division@example.com', 'status' => 'ACTIVE', 'is_active' => true,
        ]);
        $this->employee->forceFill(['division_id' => $this->division->id])->save();
        $this->encounter = $this->createEncounter();
        $fixture['user']->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($fixture['user'], 'ehealth');
        $this->withSession(['ehealth_legal_entity_uuid' => $this->legalEntity->uuid]);
        $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);
        $this->answer();
    }

    public function test_saved_draft_opens_its_page_with_the_same_values(): void
    {
        $component = $this->filledPage()
            ->assertSet('form.endedAt', '14.11.2026')
            ->set('form.note', 'Після їди')
            ->call('save')
            ->assertHasNoErrors();
        $draft = $this->draft();
        $component->assertRedirect(route('persons.encounters.eprescriptions.edit', [
            $this->legalEntity, $this->person, $this->encounter, $draft->id,
        ]));

        $this->assertSame(MedicationRequestStatus::DRAFT->value, $draft->status);
        $this->assertSame(self::MEDICATION, $draft->medicationId);
        $this->assertSame(MedicationProgramPicker::DEFAULT_ID, $draft->medicationProgramId);
        $this->assertSame('Після їди', $draft->note);

        $this->editPage($draft)
            ->assertSet('form.uuid', $draft->uuid)
            ->assertSet('form.programId', '')
            ->assertSet('form.medicationName', 'Амоксицилін 500 мг')
            ->assertSet('form.quantity', 20.0)
            ->assertSet('form.quantityCode', 'PILL')
            ->assertSet('form.durationDays', 10)
            ->assertSet('form.signature', 'По 1 таблетці двічі на день')
            ->assertSet('form.maxDosePerAdministration', 1.0)
            ->assertSet('form.maxDosePerPeriod', 2.0)
            ->call('loadPage')
            ->assertSet('medication.maxQuantity', 60.0)
            ->set('form.quantity', 40)
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $this->assertSame(40.0, (float) $this->draft()->medicationQty);
        $this->assertNothingSubmitted();
    }

    public function test_request_is_created_signed_and_stored_as_a_prescription(): void
    {
        $draft = $this->storedDraft();
        $submission = $this->submission()
            ->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', true)
            ->assertSet('form.uuid', self::REQUEST)
            ->assertDispatched('medication-request-updated');

        $request = $this->draft();
        $this->assertSame($draft->id, $request->id);
        $this->assertSame(MedicationRequestStatus::NEW->value, $request->status);
        $this->assertSame('0000-0000-0000-0001', $request->requestNumber);
        $this->editPage($request)->assertSet('isReadonly', true)->assertSet('isAwaitingSignature', true);

        $submission->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertSee('0000-0000-0000-0001');

        $request->refresh();
        $prescription = MedicationRequestRequest::whereUuid(self::PRESCRIPTION)->sole();
        $this->assertSame(MedicationRequestStatus::SIGNED->value, $request->status);
        $this->assertFalse((bool) $request->signedPrescriptionPending);
        $this->assertSame(self::PRESCRIPTION, $request->prescriptionUuid());
        $this->assertSame(MedicationRequestStatus::ACTIVE->value, $prescription->status);
        $this->assertSame(MedicationRequestRequest::TYPE_PRESCRIPTION, $prescription->resourceType);
        $this->assertSame($this->person->id, $prescription->personId);

        $this->assertSubmittedPayloads();
        app(SignatureProvider::class)->shouldHaveReceived('signData')
            ->withArgs(fn(array $payload): bool => $payload === $this->remoteRequest())
            ->once();
    }

    public function test_memo_of_the_issued_prescription_is_printed_and_the_sms_is_sent_again(): void
    {
        $this->submission()->call('openSigning', $this->storedDraft()->uuid)->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password');
        $this->answer([
            '*/medication_requests/' . self::PRESCRIPTION . '/printout_form' => Http::response(['data' => ['id' => self::PRESCRIPTION, 'printout_form' => '<div>Пам’ятка</div>']]),
            '*/actions/resend' => Http::response(['data' => [...$this->remoteRequest(), 'id' => self::PRESCRIPTION, 'status' => 'ACTIVE']]),
        ]);

        Livewire::test(MedicationRequestMemo::class, ['personId' => $this->person->id])
            ->call('printMemo', self::REQUEST)
            ->assertDispatched('medication-request-memo-prepared', html: '<div>Пам’ятка</div>')
            ->call('resendSms', self::PRESCRIPTION)
            ->assertSee(__('medication-requests.sms_resent'))
            ->call('printMemo', (string) Str::uuid())
            ->assertSee(__('medication-requests.not_issued'));
    }

    public function test_program_without_notifications_does_not_send_the_sms(): void
    {
        $prescription = $this->issuedPrescription();
        $this->cachePrograms([[
            'id' => $prescription->medicationProgramId, 'name' => 'Рецептурні', 'type' => 'MEDICATION', 'is_active' => true,
            'medical_program_settings' => ['request_notification_disabled' => true],
        ]]);

        Livewire::test(MedicationRequestMemo::class, ['personId' => $this->person->id])
            ->call('resendSms', $prescription->uuid)
            ->assertSee(__('medication-requests.notification_disabled'));

        Http::assertNotSent(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/resend'));
    }

    public function test_active_prescription_is_rejected_with_the_signed_reason(): void
    {
        $prescription = $this->issuedPrescription();
        $this->answerWithPrescription(['*/actions/reject' => Http::response(['data' => $this->remotePrescription()])]);

        $this->rejection($prescription)
            ->assertSet('showSignatureModal', true)
            ->set('form.rejectReasonCode', 'NO_REQUEST_NEEDED')
            ->set('form.rejectReason', 'Виписано помилково')
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('medication-request-updated')
            ->assertSee(__('medication-requests.rejected'));

        $prescription->refresh();
        $this->assertSame(MedicationRequestStatus::REJECTED->value, $prescription->status);
        $this->assertSame('NO_REQUEST_NEEDED', $prescription->rejectReasonCode);
        $this->assertSame(MedicationRequestStatus::SIGNED->value, $this->draft()->status);
        app(SignatureProvider::class)->shouldHaveReceived('signData')->withArgs(fn(array $payload): bool => $payload === [
            ...$this->remotePrescription(), 'reject_reason_code' => 'NO_REQUEST_NEEDED', 'reject_reason' => 'Виписано помилково',
        ])->once();
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), self::PRESCRIPTION . '/actions/reject')
            && $request->data() === ['signed_medication_reject' => 'base64-signed-payload', 'signed_content_encoding' => 'base64']);
    }

    public function test_prescription_redeemed_in_the_meantime_is_not_rejected(): void
    {
        $prescription = $this->issuedPrescription();
        $this->answerWithPrescription(status: 'COMPLETED');

        $this->rejection($prescription)
            ->set('form.rejectReasonCode', 'NO_REQUEST_NEEDED')
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertSee(__('medication-requests.not_active'));

        $this->assertSame(MedicationRequestStatus::ACTIVE->value, $prescription->fresh()->status);
        Http::assertNotSent(static fn(Request $request): bool => str_ends_with($request->url(), self::PRESCRIPTION . '/actions/reject'));
    }

    public function test_rejection_requires_a_reason_and_a_prescription_the_user_can_manage(): void
    {
        $prescription = $this->issuedPrescription();
        $this->rejection($prescription)
            ->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertHasErrors('form.rejectReasonCode');

        $prescription->forceFill(['employee_id' => null])->save();
        $this->rejection($prescription)
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('medication-requests.not_manageable'));
    }

    public function test_synchronization_stores_prescriptions_and_requests_of_the_patient(): void
    {
        $prescription = $this->issuedPrescription();
        $foundId = (string) Str::uuid();
        $this->answer([
            '*/persons/*/medication_requests*' => Http::response($this->eHealthBody([
                [...$this->remotePrescription(), 'status' => 'COMPLETED'],
                [...$this->remotePrescription(), 'id' => $foundId, 'request_number' => '0000-0000-0000-0009'],
            ])),
            '*/persons/*/medication_request_requests*' => Http::response($this->eHealthBody([[...$this->remoteRequest(), 'status' => 'SIGNED']])),
        ]);

        Livewire::test(MedicationRequestSynchronization::class, ['personId' => $this->person->id])
            ->call('synchronize')
            ->assertDispatched('medication-request-updated')
            ->assertSee(__('medication-requests.synchronized', ['count' => 3]));

        $this->assertSame(MedicationRequestStatus::COMPLETED->value, $prescription->fresh()->status);
        $this->assertSame($this->employee->id, MedicationRequestRequest::whereUuid($foundId)->sole()->employeeId);
        $this->assertSame(self::PRESCRIPTION, $this->draft()->prescriptionUuid());
    }

    public function test_incomplete_list_is_not_stored(): void
    {
        $prescription = $this->issuedPrescription();
        $this->answer(['*/persons/*/medication_requests*' => Http::response($this->eHealthBody([['id' => self::PRESCRIPTION, 'status' => 'COMPLETED']]))]);

        Livewire::test(MedicationRequestSynchronization::class, ['personId' => $this->person->id])
            ->call('synchronize')
            ->assertNotDispatched('medication-request-updated');

        $this->assertSame(MedicationRequestStatus::ACTIVE->value, $prescription->fresh()->status);
    }

    public function test_dispenses_of_the_prescription_are_shown(): void
    {
        $prescription = $this->issuedPrescription();
        $this->answer(['*/medication_dispenses*' => Http::response($this->eHealthBody([]))]);
        $component = Livewire::test(MedicationRequestDispenses::class, ['personId' => $this->person->id])
            ->call('open', $prescription->uuid)
            ->assertSet('showDispenses', false)
            ->assertSee(__('medication-requests.not_dispensed'));

        $this->answer(['*/medication_dispenses*' => Http::response($this->eHealthBody([[
            'id' => (string) Str::uuid(), 'status' => 'PROCESSED', 'dispensed_at' => '2026-11-06',
            'inserted_at' => '2026-11-06T10:00:00Z', 'updated_at' => '2026-11-06T10:00:00Z',
            'medication_request' => ['id' => self::PRESCRIPTION, 'status' => 'COMPLETED'],
        ]]))]);
        $component->call('open', $prescription->uuid)
            ->assertSet('showDispenses', true)
            ->assertSee('06.11.2026')
            ->assertSee(__('medication-requests.dispense_statuses.PROCESSED'));
    }

    public function test_program_rejected_by_ehealth_keeps_the_draft(): void
    {
        $draft = $this->storedDraft();
        $this->answer(['*/prequalify' => Http::response(['data' => [[
            'program_id' => MedicationProgramPicker::DEFAULT_ID, 'program_name' => 'Рецептурні', 'status' => 'INVALID',
            'rejection_reason' => 'Пацієнт має чинний рецепт',
        ]]])]);

        $this->submission()->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee('Пацієнт має чинний рецепт');

        $this->assertSame(MedicationRequestStatus::DRAFT->value, $this->draft()->status);
        Http::assertNotSent(static fn(Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/medication_request_requests'));
    }

    public function test_incomplete_response_to_the_creation_is_not_stored(): void
    {
        $draft = $this->storedDraft();
        $this->answer(['*/api/medication_request_requests' => Http::response(['data' => ['id' => self::REQUEST, 'status' => 'NEW']], 201)]);

        $this->submission()->call('openSigning', $draft->uuid)->assertSet('showSignatureModal', false);

        $this->assertSame($draft->uuid, $this->draft()->uuid);
        $this->assertSame(MedicationRequestStatus::DRAFT->value, $this->draft()->status);
    }

    #[DataProvider('unsignableRequests')]
    public function test_request_changed_in_ehealth_is_not_signed(array $attributes, string $message): void
    {
        $submission = $this->submission()->call('openSigning', $this->storedDraft()->uuid)->assertSet('showSignatureModal', true);
        $this->answer(['*/persons/*/medication_request_requests/*' => Http::response(['data' => [...$this->remoteRequest(), ...$attributes]])]);

        $submission->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password')
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('medication-requests.' . $message));

        app(SignatureProvider::class)->shouldNotHaveReceived('signData');
        Http::assertNotSent(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/sign'));
    }

    public static function unsignableRequests(): array
    {
        return [
            'another request' => [['id' => (string) Str::uuid()], 'signing_details_wrong_request'],
            'another patient' => [['person' => ['id' => (string) Str::uuid()]], 'signing_details_wrong_patient'],
            'signed already' => [['status' => 'SIGNED'], 'signing_details_not_new'],
            'no dosage' => [['dosage_instruction' => null], 'signing_details_incomplete'],
        ];
    }

    public function test_unsigned_request_is_rejected_and_becomes_a_new_draft(): void
    {
        $this->submission()->call('openSigning', $this->storedDraft()->uuid)
            ->call('reopen', self::REQUEST)
            ->assertSee(__('medication-requests.reopened'));

        $draft = $this->draft();
        $this->assertNotSame(self::REQUEST, $draft->uuid);
        $this->assertNull($draft->requestNumber);
        $this->editPage($draft)->assertSet('isReadonly', false)->assertSet('form.quantity', 20.0);
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), self::REQUEST . '/actions/reject'));
    }

    #[DataProvider('invalidValues')]
    public function test_values_outside_the_limits_are_not_stored(array $values, string $field): void
    {
        $page = $this->filledPage();

        foreach ($values as $property => $value) {
            $page->set($property, $value);
        }

        $page->call('save')->assertHasErrors($field);
        $this->assertSame(0, MedicationRequestRequest::wherePersonId($this->person->id)->count());
    }

    public static function invalidValues(): array
    {
        return [
            'above the maximum quantity' => [['form.quantity' => 80], 'form.quantity'],
            'not a multiple of the package' => [['form.quantity' => 25], 'form.quantity'],
            'not enough for the course' => [['form.durationDays' => 11], 'form.quantity'],
            'above the maximum daily dose' => [['form.maxDosePerPeriod' => 7, 'form.quantity' => 60, 'form.durationDays' => 5], 'form.maxDosePerPeriod'],
            'unconfirmed daily dose' => [['form.maxDosePerPeriod' => 4, 'form.quantity' => 40], 'form.isDoseExcessConfirmed'],
            'single dose above the daily one' => [['form.maxDosePerAdministration' => 3], 'form.maxDosePerAdministration'],
            'start in the past' => [['form.startedAt' => '04.11.2026'], 'form.startedAt'],
            'course too long' => [['form.durationDays' => 91], 'form.durationDays'],
        ];
    }

    public function test_confirmed_daily_dose_marks_the_signature(): void
    {
        $this->filledPage()
            ->set('form.quantity', 40)
            ->set('form.maxDosePerPeriod', 4)
            ->assertSee('перевищено підтримуючу добову дозу')
            ->set('form.isDoseExcessConfirmed', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('(!) По 1 таблетці двічі на день', $this->draft()->dosageInstructions()->sole()->text);
        $this->editPage($this->draft())
            ->assertSet('form.signature', 'По 1 таблетці двічі на день')
            ->assertSet('form.isDoseExcessConfirmed', true);
    }

    public function test_prescription_under_a_care_plan_takes_the_medication_and_the_quantity_left(): void
    {
        $activity = $this->activity(50);
        $page = $this->createPage()
            ->set('isInCarePlan', true)
            ->set('carePlanId', (string) $activity->carePlanId)
            ->set('activityId', (string) $activity->id)
            ->assertSet('form.medicationId', self::MEDICATION)
            ->assertSet('remainingQuantity', 50.0);

        $this->fillDosage($page)->set('form.quantity', 60)->call('save')->assertHasErrors('form.quantity');
        $page->set('form.quantity', 40)->call('save')->assertHasNoErrors();

        $draft = $this->draft();
        $this->assertSame($activity->uuid, $draft->basedOn->value);
        $this->editPage($draft)->assertSet('isInCarePlan', true)->assertSet('activityId', (string) $activity->id);

        $this->submission()->call('openSigning', $draft->uuid)->assertSet('showSignatureModal', true);
        Http::assertSent(static fn(Request $request): bool => str_ends_with($request->url(), '/medication_request_requests')
            && data_get($request->data(), 'medication_request_request.based_on.1.identifier.value') === $activity->uuid);
    }

    public function test_patient_page_offers_only_encounters_finished_today(): void
    {
        $this->finishEncounter($this->encounter, now());
        $yesterday = $this->createEncounter();
        $this->finishEncounter($yesterday, now()->subDay());

        $page = Livewire::test(PatientMedicationRequestRequestCreate::class, [
            'legalEntity' => $this->legalEntity, 'person' => $this->person,
        ]);

        $this->assertSame([$this->encounter->id], array_column($page->instance()->encounters(), 'id'));
        $this->get(route('persons.medication-requests.create', [$this->legalEntity, $this->person]))->assertOk();
        $page->set('selectedEncounterId', (string) $this->encounter->id)->assertSet('form.encounterUuid', $this->encounter->uuid);
    }

    public function test_page_opened_from_a_care_plan_is_based_on_the_activity(): void
    {
        $this->finishEncounter($this->encounter, now());
        $activity = $this->activity(50);
        $parameters = ['legalEntity' => $this->legalEntity, 'person' => $this->person];

        Livewire::withQueryParams(['activity' => (string) $activity->id])
            ->test(PatientMedicationRequestRequestCreate::class, $parameters)
            ->assertSeeHtml('wire:init="loadPage"')
            ->call('loadPage')
            ->assertSet('encounterId', $this->encounter->id)
            ->assertSet('isInCarePlan', true)
            ->assertSet('activityId', (string) $activity->id)
            ->assertSet('form.medicationId', self::MEDICATION)
            ->assertSet('remainingQuantity', 50.0);

        Livewire::withQueryParams(['activity' => '0'])
            ->test(PatientMedicationRequestRequestCreate::class, $parameters)
            ->call('loadPage')
            ->assertSet('isInCarePlan', false)
            ->assertSee(__('referrals.activity_required'));
    }

    public function test_program_not_covering_the_diagnosis_is_refused(): void
    {
        $programId = (string) Str::uuid();
        $this->cachePrograms([[
            'id' => $programId, 'name' => 'Діабет', 'type' => 'MEDICATION', 'is_active' => true,
            'medical_program_settings' => ['conditions_icd10_am_allowed' => ['E11']],
        ]]);

        $this->createPage()->set('form.programId', $programId)->assertHasErrors('form.programId');
    }

    public function test_medications_are_searched_within_the_chosen_program(): void
    {
        $programId = (string) Str::uuid();
        $this->cachePrograms([
            ['id' => $programId, 'name' => 'Доступні ліки', 'type' => 'MEDICATION', 'is_active' => true],
            ['id' => (string) Str::uuid(), 'name' => 'Закрита', 'type' => 'MEDICATION', 'is_active' => true, 'medication_request_allowed' => false],
            ['id' => (string) Str::uuid(), 'name' => 'Послуги', 'type' => 'SERVICE', 'is_active' => true],
        ]);
        $page = $this->filledPage();
        $this->assertSame([$programId], array_column($page->instance()->programs(), 'id'));

        $page->set('form.programId', $programId)
            ->assertSet('form.medicationId', '')
            ->set('medicationQuery', 'амокси')
            ->call('searchMedications');

        Http::assertSent(static fn(Request $request): bool => str_contains($request->url(), '/drugs')
            && $request->data()['medical_program_id'] === $programId
            && $request->data()['medication_request_allowed'] === 'true');
    }

    public function test_deleted_draft_leaves_nothing_behind(): void
    {
        $draft = $this->storedDraft();

        $this->editPage($draft)->call('deleteDraft')->assertRedirect();

        $this->assertModelMissing($draft);
        $this->assertNothingSubmitted();
    }

    protected function createPage(): Testable
    {
        return Livewire::test(EncounterMedicationRequestRequestCreate::class, $this->pageParameters());
    }

    protected function editPage(MedicationRequestRequest $request): Testable
    {
        return Livewire::test(
            EncounterMedicationRequestRequestEdit::class,
            $this->pageParameters() + ['medicationRequest' => $request->id],
        );
    }

    protected function submission(): Testable
    {
        return Livewire::test(MedicationRequestRequestSubmission::class, ['personId' => $this->person->id]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function pageParameters(): array
    {
        return [
            'legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null, 'encounter' => $this->encounter,
        ];
    }

    protected function filledPage(): Testable
    {
        return $this->fillDosage($this->createPage()
            ->set('medicationQuery', 'амокси')
            ->call('searchMedications')
            ->assertSet('foundMedications.0.uuid', self::MEDICATION)
            ->call('selectMedication', self::MEDICATION));
    }

    protected function fillDosage(Testable $page): Testable
    {
        return $page->set('form.quantity', 20)
            ->set('form.durationDays', 10)
            ->set('form.signature', 'По 1 таблетці двічі на день')
            ->set('form.maxDosePerAdministration', 1)
            ->set('form.maxDosePerPeriod', 2);
    }

    protected function storedDraft(): MedicationRequestRequest
    {
        $this->filledPage()->call('save')->assertHasNoErrors();

        return $this->draft();
    }

    /**
     * Prescription eHealth created from a signed request.
     */
    protected function issuedPrescription(): MedicationRequestRequest
    {
        $this->submission()->call('openSigning', $this->storedDraft()->uuid)->set('form.knedp', 'ca-1')
            ->call('sign', base64_encode('key-container'), 'synthetic-password');
        $this->fakeSignatureService();

        return MedicationRequestRequest::whereUuid(self::PRESCRIPTION)->sole();
    }

    protected function rejection(MedicationRequestRequest $prescription): Testable
    {
        return Livewire::test(MedicationRequestRejection::class, ['personId' => $this->person->id])->call('open', $prescription->uuid);
    }

    /**
     * Prescription as eHealth keeps it.
     *
     * @return array<string, mixed>
     */
    protected function remotePrescription(string $status = 'ACTIVE'): array
    {
        return [...$this->remoteRequest(), 'id' => self::PRESCRIPTION, 'status' => $status];
    }

    protected function answerWithPrescription(array $answers = [], string $status = 'ACTIVE'): void
    {
        $this->answer($answers + [
            '*/persons/*/medication_requests/*' => Http::response(['data' => $this->remotePrescription($status)]),
        ]);
    }

    /**
     * The only request of the patient as it is stored now.
     */
    protected function draft(): MedicationRequestRequest
    {
        return MedicationRequestRequest::wherePersonId($this->person->id)->onlyRequests()->sole();
    }

    /**
     * Answer the requests of the clients, the given answers first.
     *
     * @param  array<string, mixed>  $answers
     */
    protected function answer(array $answers = []): void
    {
        $this->fakeEHealth($answers + [
            '*/actions/sign' => Http::response(['data' => [
                ...$this->remoteRequest(), 'id' => self::PRESCRIPTION, 'status' => 'ACTIVE',
            ]]),
            '*/actions/reject' => Http::response(['data' => [...$this->remoteRequest(), 'status' => 'REJECTED']]),
            '*/prequalify' => Http::response(['data' => [[
                'program_id' => MedicationProgramPicker::DEFAULT_ID, 'program_name' => 'Рецептурні', 'status' => 'VALID',
            ]]]),
            '*/persons/*/medication_request_requests/*' => Http::response(['data' => $this->remoteRequest()]),
            '*/api/medication_request_requests' => Http::response(['data' => $this->remoteRequest()], 201),
            '*/drugs*' => Http::response($this->eHealthBody([$this->drug()])),
            '*' => Http::response($this->eHealthBody([])),
        ]);

        foreach ([DrugApi::class, MedicationDispenseApi::class, MedicationRequestApi::class, MedicationRequestRequestApi::class] as $class) {
            $factory = Http::getFacadeRoot();
            $api = new $class($factory);
            $api->stub((fn() => $this->stubCallbacks)->call($factory));
            $this->instance($class, $api);
        }
    }

    /**
     * Request to issue the prescription as eHealth keeps it.
     *
     * @return array<string, mixed>
     */
    protected function remoteRequest(): array
    {
        return $this->medicationRequestResource([
            'id' => self::REQUEST,
            'person' => ['id' => $this->person->uuid],
            'employee' => ['id' => $this->employee->uuid],
            'division' => ['id' => $this->division->uuid],
            'legal_entity' => ['id' => $this->legalEntity->uuid],
            'context' => ['identifier' => [
                'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'encounter']]],
                'value' => $this->encounter->uuid,
            ]],
            'medication_info' => [
                'medication_id' => self::MEDICATION, 'medication_name' => 'Амоксицилін 500 мг', 'medication_qty' => 20,
            ],
            'medical_program' => ['id' => MedicationProgramPicker::DEFAULT_ID, 'name' => 'Рецептурні'],
            'created_at' => '2026-11-05',
            'started_at' => '2026-11-05',
            'ended_at' => '2026-11-14',
            'based_on' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function drug(): array
    {
        return [
            'id' => self::MEDICATION,
            'name' => 'Амоксицилін 500 мг',
            'form' => 'TABLET',
            'daily_dosage' => 3,
            'ingredients' => [[
                'id' => (string) Str::uuid(), 'name' => 'Амоксицилін', 'is_primary' => true,
                'dosage' => ['numerator_unit' => 'MG', 'numerator_value' => 500, 'denumerator_unit' => 'PILL', 'denumerator_value' => 1],
            ]],
            'program_medications' => [['id' => (string) Str::uuid(), 'medication_request_allowed' => true, 'max_daily_dosage' => 6]],
            'packages' => [[
                'package_qty' => 20, 'package_min_qty' => 20, 'max_request_dosage' => 60,
                'container_dosage' => ['numerator_unit' => 'PILL', 'numerator_value' => 10],
            ]],
        ];
    }

    /**
     * Add the reasons of the rejection to the cached dictionaries.
     */
    protected function cacheRejectReasons(): void
    {
        Cache::forever(BasicDictionary::KEY, [...Cache::get(BasicDictionary::KEY, []), [
            'name' => 'MEDICATION_REQUEST_REJECT_REASON',
            'values' => [['code' => 'NO_REQUEST_NEEDED', 'description' => 'Рецепт не потрібний', 'is_active' => true]],
        ]]);
    }

    protected function cachePrograms(array $programs): void
    {
        Cache::forever(MedicalProgramDictionary::KEY, $programs);
        Cache::forever(MedicalProgramDictionary::KEY . ':fresh', true);
        $this->app->forgetInstance(DictionaryManager::class);
    }

    protected function activity(float $quantity): CarePlanActivity
    {
        $carePlan = $this->createFhirCarePlan([
            'person_id' => $this->person->id, 'legal_entity_id' => $this->legalEntity->id,
            'author_id' => $this->employee->id, 'status' => 'active',
        ]);
        $this->grantCarePlanWriteApproval($carePlan, $this->employee);

        return $this->createFhirCarePlanActivity([
            'care_plan_id' => $carePlan->id, 'author_id' => $this->employee->id, 'status' => 'scheduled',
            'kind' => 'medication_request', 'product_reference' => self::MEDICATION, 'quantity' => $quantity,
            'quantity_system' => 'MEDICATION_UNIT', 'quantity_code' => 'PILL',
        ]);
    }

    protected function createEncounter(): Encounter
    {
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'status' => 'active', 'name' => 'Епізод',
            'managing_organization_id' => Identifier::create(['value' => $this->legalEntity->uuid])->id,
        ]);

        return Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => EncounterStatus::FINISHED->value,
            'episode_id' => Identifier::create(['value' => $episode->uuid])->id,
            'performer_id' => Identifier::create(['value' => $this->employee->uuid])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
            'ehealth_inserted_at' => now(),
        ]);
    }

    protected function finishEncounter(Encounter $encounter, CarbonInterface $end): void
    {
        $encounter->period()->create(['start' => $end->copy()->subHour()->utc(), 'end' => $end->copy()->utc()]);
    }

    protected function assertSubmittedPayloads(): void
    {
        $payload = Http::recorded(static fn(Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/medication_request_requests'))->sole()[0]['medication_request_request'];

        $this->assertSame($this->person->uuid, $payload['person_id']);
        $this->assertSame($this->employee->uuid, $payload['employee_id']);
        $this->assertSame($this->division->uuid, $payload['division_id']);
        $this->assertSame(['2026-11-05', '2026-11-05', '2026-11-14'], [$payload['created_at'], $payload['started_at'], $payload['ended_at']]);
        $this->assertSame(['order', 'community'], [$payload['intent'], $payload['category']]);
        $this->assertSame(MedicationProgramPicker::DEFAULT_ID, $payload['medical_program_id']);
        $this->assertEquals(20, $payload['medication_qty']);
        $this->assertSame($this->encounter->uuid, data_get($payload, 'context.identifier.value'));
        $this->assertFalse(data_get($payload, 'dosage_instruction.0.as_needed_boolean'));
        $this->assertEquals(2, data_get($payload, 'dosage_instruction.0.max_dose_per_period.numerator.value'));
        $this->assertArrayNotHasKey('based_on', $payload);
        $this->assertArrayNotHasKey('inform_with', $payload);

        $signed = Http::recorded(static fn(Request $request): bool => str_ends_with($request->url(), '/actions/sign'))->sole()[0];
        $this->assertSame(
            ['signed_medication_request_request' => 'base64-signed-payload', 'signed_content_encoding' => 'base64'],
            $signed->data(),
        );
    }

    protected function assertNothingSubmitted(): void
    {
        Http::assertNotSent(static fn(Request $request): bool => $request->method() !== 'GET');
    }
}
