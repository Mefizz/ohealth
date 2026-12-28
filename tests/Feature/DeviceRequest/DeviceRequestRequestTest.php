<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Classes\eHealth\Api\DeviceDefinition;
use App\Classes\eHealth\Api\Patient\DeviceRequest as DeviceRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Enums\DeviceRequest\CodeType;
use App\Enums\JobStatus;
use App\Enums\Person\DeviceRequestStatus;
use App\Enums\Person\EncounterStatus;
use App\Http\Middleware\EnsureSingleSession;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\DeviceRequestRequest\DeviceRequestRequestEdit;
use App\Livewire\DeviceRequestRequest\DeviceRequestRequestSubmission;
use App\Livewire\DeviceRequestRequest\EncounterDeviceRequestRequestCreate;
use App\Livewire\DeviceRequestRequest\PatientDeviceRequestRequestCreate;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\User;
use App\Policies\EncounterPolicy;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\Concerns\CachesDeviceDictionaries;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class DeviceRequestRequestTest extends TestCase
{
    use BuildsDeviceRequestResponses;
    use CachesDeviceDictionaries;
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected const string MODEL = '55555555-5555-4555-8555-555555555555';

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected User $user;

    protected Encounter $encounter;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('uk');
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
        Bus::fake();
        Notification::fake();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00+02:00'));
        $this->fakeSignatureService();
        $this->cacheDeviceDictionaries();
        $this->partialMock(EncounterPolicy::class)->shouldReceive('view')->andReturn(Response::allow());

        $fixture = $this->compositionFixture(scopes: [
            'encounter:read', 'patient_summary:read', 'device_request:write', 'device_request:read', 'care_plan:read', 'care_plan:write',
        ]);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->user = $fixture['user'];
        $this->encounter = $this->createEncounter(now());
        $this->user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($this->user, 'ehealth');
        $this->withSession(['ehealth_legal_entity_uuid' => $this->legalEntity->uuid]);
        $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);
        $this->answer();
    }

    public function test_saved_draft_opens_its_page_with_the_same_values(): void
    {
        $component = $this->filledPage()
            ->set('form.note', 'Для самоконтролю')
            ->set('form.parameterValues', [self::PARAMETER . 'width' => ['value' => '12.5', 'code' => 'cm']])
            ->call('save')
            ->assertHasNoErrors();
        $draft = $this->draft();

        $component->assertRedirect(route('persons.device-requests.edit', [$this->legalEntity, $this->person, $draft->uuid]));
        $this->assertSame(DeviceRequestStatus::DRAFT->value, $draft->status);
        $this->assertSame('30221', $draft->deviceId);
        $this->assertSame(self::PROGRAM, $draft->programId);
        $this->assertSame($this->encounter->uuid, $draft->context->value);

        $this->editPage($draft)
            ->assertSet('form.deviceName', 'Тест-смужки')
            ->assertSet('form.quantity', 100)
            ->assertSet('form.note', 'Для самоконтролю')
            ->assertSet('form.parameterValues', [self::PARAMETER . 'width' => ['value' => '12.5', 'code' => 'cm']])
            ->assertSet('form.startTime', '12:30')
            ->assertSet('isReadonly', false)
            ->assertSee(__('device-requests.check_in_ehealth'));

        $this->assertNothingSubmitted();
    }

    public function test_draft_is_checked_signed_and_followed_until_ehealth_processes_it(): void
    {
        $draft = $this->storedDraft();
        $page = $this->editPage($draft);

        $this->submission()
            ->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', true)
            ->set('form.knedp', 'provider')
            ->call('sign', base64_encode('container'), 'secret')
            ->assertHasNoErrors()
            ->assertSet('showSignatureModal', false)
            ->assertDispatched('device-request-updated')
            ->assertSee(__('device-requests.submission_pending'));

        $this->assertSubmittedPayloads();
        $page->call('checkSubmission')->assertSet('isSubmissionPending', true)->assertSet('isReadonly', true);
        Bus::assertBatched(static fn($batch): bool => $batch->jobs->first() instanceof RemoteEHealthLinksProcessing);

        $this->processJob($draft, JobStatus::PROCESSED, [
            'response_data' => new DeviceRequestDetails($this->issuedResource($draft)),
        ]);

        $draft->refresh();
        $this->assertSame(DeviceRequestStatus::ACTIVE->value, $draft->status);
        $this->assertSame('AAAA-1111-BBBB-2222', $draft->requestNumber);
        $page->call('checkSubmission')
            ->assertSet('isSubmissionPending', false)
            ->assertSet('isReadonly', true)
            ->assertSee('AAAA-1111-BBBB-2222')
            ->assertSee('код погашення надіслано пацієнту');
    }

    public function test_rejected_submission_returns_the_draft_with_the_reason(): void
    {
        $draft = $this->storedDraft();
        $this->sign($draft);

        $this->processJob($draft, JobStatus::FAILED, ['error' => ['message' => 'Synthetic rejection']]);

        $this->assertSame(DeviceRequestStatus::DRAFT->value, $draft->refresh()->status);
        $this->openedPage($draft)->assertSet('isReadonly', false)->assertSee('Synthetic rejection');
    }

    public function test_submission_without_a_receipt_is_finished_by_the_device_request_ehealth_keeps(): void
    {
        $draft = $this->storedDraft();
        $this->sign($draft);
        $draft->ehealthLinks()->update(['href' => null]);
        $this->answer(['*/device_requests/' . $draft->uuid => Http::response(['data' => $this->issuedResource($draft)])]);

        $this->submission()
            ->call('sync', $draft->uuid)
            ->assertDispatched('device-request-updated')
            ->assertSee('AAAA-1111-BBBB-2222');

        $this->assertSame(DeviceRequestStatus::ACTIVE->value, $draft->refresh()->status);
        $this->assertFalse($draft->isSubmissionPending());
    }

    public function test_malformed_device_request_is_not_stored(): void
    {
        $draft = $this->storedDraft();
        $this->sign($draft);
        $resource = $this->issuedResource($draft);
        unset($resource['requisition']);
        $this->answer(['*/device_requests/' . $draft->uuid => Http::response(['data' => $resource])]);

        $this->submission()->call('sync', $draft->uuid)->assertSee(__('device-requests.submission_refresh_failed'));

        $this->assertSame(DeviceRequestStatus::DRAFT->value, $draft->refresh()->status);
        $this->assertTrue($draft->isSubmissionPending());
    }

    public function test_submitted_draft_is_neither_signed_again_nor_changed(): void
    {
        $draft = $this->storedDraft();
        $page = $this->editPage($draft)->call('confirmPhoneNumber');
        $this->sign($draft);

        $this->submission()
            ->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee(__('device-requests.draft_not_editable'));
        $page->set('form.note', 'Інша')->call('save')->assertSee(__('device-requests.draft_not_editable'));
        $page->call('deleteDraft')->assertSee(__('device-requests.draft_not_editable'));

        $this->assertNull($draft->refresh()->note);
    }

    public function test_program_rejected_by_ehealth_is_not_signed(): void
    {
        $draft = $this->storedDraft();
        $this->answer(['*/prequalify' => Http::response(['data' => [[
            'program_id' => self::PROGRAM, 'program_name' => 'Тест-смужки', 'status' => 'INVALID', 'rejection_reason' => 'Synthetic mismatch',
        ]]])]);

        $this->submission()
            ->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', false)
            ->assertSee('Synthetic mismatch');

        $this->assertFalse(Cache::has(MedicalProgramDictionary::KEY . ':fresh'));
        $this->assertNothingSubmitted();
    }

    public function test_assistive_device_is_requested_without_a_program_and_a_quantity(): void
    {
        $this->createPage()
            ->call('selectType', self::WHEELCHAIR)
            ->set('form.parameterValues.' . self::PARAMETER . 'brakes', '0')
            ->call('save')
            ->assertHasNoErrors();
        $draft = $this->draft();

        $this->assertNull($draft->quantity);
        $this->sign($draft);

        Http::assertNotSent(static fn(Request $request): bool => str_ends_with($request->url(), '/prequalify'));
        Http::assertNotSent(static fn(Request $request): bool => str_contains($request->url(), 'device_definitions'));
        $payload = $draft->requestPayload;
        $this->assertSame([['code' => ['coding' => [['system' => 'device_request_code_parameter', 'code' => 'brakes']]], 'value_boolean' => false]], $payload['parameter']);
        $this->assertArrayNotHasKey('quantity', $payload);
        $this->assertArrayNotHasKey('program', $payload);
    }

    public function test_model_is_found_by_its_name_and_requested(): void
    {
        $this->createPage()
            ->set('form.programId', self::PROGRAM)
            ->set('form.codeType', CodeType::DEVICE_DEFINITION->value)
            ->set('modelQuery', 'смужки')
            ->call('searchModels')
            ->assertSet('foundModels.0.uuid', self::MODEL)
            ->call('selectModel', self::MODEL)
            ->assertSet('form.deviceName', 'Тест-смужки')
            ->set('form.quantity', 50)
            ->call('confirmPhoneNumber')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(self::MODEL, $this->draft()->requestPayload['code_reference']['identifier']['value']);
        $this->assertArrayNotHasKey('code', $this->draft()->requestPayload);
        Http::assertSent(static fn(Request $request): bool => str_contains($request->url(), 'device_definitions')
            && $request['name'] === 'смужки' && $request['medical_program_id'] === self::PROGRAM && $request['is_active'] === 'true');
    }

    #[DataProvider('invalidValues')]
    public function test_values_outside_the_limits_are_not_stored(array $values, string $field): void
    {
        $page = $this->filledPage();

        foreach ($values as $name => $value) {
            $page->set($name, $value);
        }

        $page->call('save')->assertHasErrors($field)->assertNoRedirect();

        $this->assertSame(0, DeviceRequestRequest::wherePersonId($this->person->id)->count());
    }

    public static function invalidValues(): array
    {
        $width = 'form.parameterValues.' . self::PARAMETER . 'width';

        return [
            'no quantity' => [['form.quantity' => ''], 'form.quantity'],
            'incomplete package' => [['form.quantity' => 70], 'form.quantity'],
            'more than the daily limit' => [['form.endedAt' => '10.11.2026', 'form.quantity' => 100], 'form.quantity'],
            'other unit' => [['form.quantityCode' => 'pair'], 'form.quantity'],
            'longer than the program allows' => [['form.endedAt' => '05.02.2027'], 'form.endedAt'],
            'malformed date' => [['form.startedAt' => '31.02.2027'], 'form.startedAt'],
            'start in the past' => [['form.startTime' => '08:00'], 'form.startTime'],
            'parameter without a unit' => [[$width => ['value' => '5', 'code' => '']], $width . '.code'],
            'parameter which is not a number' => [[$width => ['value' => 'abc', 'code' => 'cm']], $width . '.value'],
            'reason of another patient' => [
                ['form.reasonReference' => [['uuid' => '77777777-7777-4777-8777-777777777777', 'type' => 'condition']]],
                'form.reasonReference.0.uuid',
            ],
        ];
    }

    public function test_required_parameter_has_to_be_filled(): void
    {
        $this->createPage()
            ->call('selectType', self::WHEELCHAIR)
            ->call('confirmPhoneNumber')
            ->call('save')
            ->assertHasErrors('form.parameterValues.' . self::PARAMETER . 'brakes');
    }

    public function test_phone_number_has_to_be_confirmed(): void
    {
        $this->answerWithPhone();
        $page = $this->filledPage(false)->assertSet('phoneNumber', '+380501112233');

        $page->call('save')->assertHasErrors('form.confirmedPhone')->assertSee('1677');
        $page->call('confirmPhoneNumber')->call('save')->assertHasNoErrors();
        $this->assertSame('+380501112233', $this->draft()->requestPayload['data']['confirmed_phone']);

        $this->editPage($this->draft())->assertSet('form.confirmedPhone', '');
    }

    public function test_program_requiring_a_care_plan_is_refused_without_it(): void
    {
        $this->createPage()
            ->set('form.programId', self::PLAN_PROGRAM)
            ->assertSet('isInCarePlan', true)
            ->set('isInCarePlan', false)
            ->call('selectType', self::STRIPS)
            ->set('form.quantity', 50)
            ->call('confirmPhoneNumber')
            ->call('save')
            ->assertHasErrors('form.programId')
            ->assertSee(__('device-requests.validation.care_plan_required'));
    }

    public function test_request_under_a_care_plan_takes_the_device_and_the_quantity_left(): void
    {
        $activity = $this->activity(100);
        $page = Livewire::withQueryParams(['activity' => $activity->id])
            ->test(PatientDeviceRequestRequestCreate::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->call('loadPage')
            ->assertSet('encounterId', $this->encounter->id)
            ->assertSet('activityId', (string) $activity->id)
            ->assertSet('form.deviceId', self::MODEL)
            ->assertSet('form.programId', self::PLAN_PROGRAM)
            ->assertSet('remainingQuantity', 100.0)
            ->assertSet('quantityOptions', [50, 100])
            ->call('confirmPhoneNumber');

        $page->set('form.quantity', 150)->call('save')->assertHasErrors('form.quantity');
        $page->set('form.quantity', 50)->call('save')->assertHasNoErrors();

        $draft = $this->draft();
        $this->assertSame($activity->uuid, $draft->basedOn->value);
        $this->assertSame(
            [$activity->carePlan->uuid, $activity->uuid],
            array_column(array_column($draft->requestPayload['based_on'], 'identifier'), 'value'),
        );
        $this->editPage($draft)->assertSet('activityId', (string) $activity->id)->assertSet('remainingQuantity', 100.0);
    }

    public function test_activity_of_another_patient_is_not_offered(): void
    {
        $activity = $this->activity(100);
        $activity->carePlan->forceFill(['person_id' => Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE'])->id])->save();

        Livewire::withQueryParams(['activity' => $activity->id])
            ->test(PatientDeviceRequestRequestCreate::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->call('loadPage')
            ->assertSet('activityId', '')
            ->assertSet('form.basedOn', [])
            ->assertSee(__('referrals.activity_required'));
    }

    public function test_only_encounters_finished_today_are_offered(): void
    {
        $this->createEncounter(now()->subDay());

        Livewire::test(PatientDeviceRequestRequestCreate::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSet('encounters', fn(array $encounters): bool => array_column($encounters, 'id') === [$this->encounter->id]);
    }

    #[DataProvider('localTimes')]
    public function test_today_is_the_day_of_the_application_timezone(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, config('app.timezone')));
        $today = $this->createEncounter(now());
        $this->createEncounter(now()->subDay());

        Livewire::test(PatientDeviceRequestRequestCreate::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSet('encounters', fn(array $encounters): bool => array_column($encounters, 'id') === [$today->id]);
    }

    public static function localTimes(): array
    {
        return [
            'daytime' => ['2026-10-27 12:30:00'],
            'late evening' => ['2026-10-27 23:30:00'],
            'after midnight' => ['2026-10-28 00:30:00'],
            'summer offset' => ['2026-08-13 23:30:00'],
        ];
    }

    public function test_request_is_not_stored_in_an_encounter_finished_before(): void
    {
        $page = $this->filledPage();
        $this->encounter->period()->update(['end' => now()->subDay()->utc()]);

        $page->call('save')->assertSee(__('device-requests.validation.encounter_unavailable'));

        $this->assertSame(0, DeviceRequestRequest::wherePersonId($this->person->id)->count());
    }

    public function test_deleted_draft_leaves_nothing_behind(): void
    {
        $draft = $this->storedDraft();
        $contextId = $draft->contextId;

        $this->editPage($draft)->call('deleteDraft')->assertRedirect();

        $this->assertModelMissing($draft);
        $this->assertDatabaseMissing('identifiers', ['id' => $contextId]);
    }

    public function test_pages_are_opened_only_for_the_patient_and_by_a_doctor(): void
    {
        $draft = $this->storedDraft();
        $url = route('persons.device-requests.edit', [$this->legalEntity, $this->person, $draft->uuid]);
        $foreign = route('persons.device-requests.edit', [$this->legalEntity, Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']), $draft->uuid]);

        $this->get(route('persons.encounters.device-requests.create', [$this->legalEntity, $this->person, $this->encounter]))->assertOk();
        $this->get($url)->assertOk();
        $this->get($foreign)->assertNotFound();

        $this->employee->forceFill(['employee_type' => 'ASSISTANT'])->save();
        $this->get($url)->assertNotFound();
    }

    protected function createPage(): Testable
    {
        return Livewire::test(EncounterDeviceRequestRequestCreate::class, [
            'legalEntity' => $this->legalEntity, 'person' => $this->person, 'encounter' => $this->encounter,
        ]);
    }

    protected function editPage(DeviceRequestRequest $request): Testable
    {
        return $this->openedPage($request)->call('loadPage');
    }

    /**
     * Page of the draft before the device is loaded.
     */
    protected function openedPage(DeviceRequestRequest $request): Testable
    {
        return Livewire::test(DeviceRequestRequestEdit::class, [
            'legalEntity' => $this->legalEntity, 'person' => $this->person, 'deviceRequest' => $request->uuid,
        ]);
    }

    protected function submission(): Testable
    {
        return Livewire::test(DeviceRequestRequestSubmission::class, ['personId' => $this->person->id]);
    }

    /**
     * Page with test strips requested under the program.
     */
    protected function filledPage(bool $isPhoneConfirmed = true): Testable
    {
        $page = $this->createPage()
            ->set('form.programId', self::PROGRAM)
            ->call('selectType', self::STRIPS)
            ->assertSet('form.quantityCode', 'piece')
            ->set('form.quantity', 100);

        return $isPhoneConfirmed ? $page->call('confirmPhoneNumber') : $page;
    }

    protected function storedDraft(): DeviceRequestRequest
    {
        $this->answerWithPhone();
        $this->filledPage()->call('save')->assertHasNoErrors();

        return $this->draft();
    }

    protected function draft(): DeviceRequestRequest
    {
        return DeviceRequestRequest::wherePersonId($this->person->id)->sole();
    }

    protected function sign(DeviceRequestRequest $draft): void
    {
        $this->submission()
            ->call('openSigning', $draft->uuid)
            ->assertSet('showSignatureModal', true)
            ->set('form.knedp', 'provider')
            ->call('sign', base64_encode('container'), 'secret')
            ->assertHasNoErrors();
        $this->assertTrue($draft->isSubmissionPending());
    }

    protected function processJob(DeviceRequestRequest $draft, JobStatus $status, array $details): void
    {
        RemoteEHealthLinksProcessing::finishSubmission(
            $draft->ehealthLinks()->sole(),
            ['status' => $status->value, 'status_code' => $status === JobStatus::PROCESSED ? 200 : 422, ...$details],
            $this->user,
            $this->legalEntity,
        );
    }

    /**
     * Submitted draft as eHealth returns it.
     *
     * @return array<string, mixed>
     */
    protected function issuedResource(DeviceRequestRequest $draft): array
    {
        return $this->deviceRequestResource([
            'id' => $draft->uuid,
            'subject' => $this->deviceReference('patient', $this->person->uuid),
            'encounter' => $this->deviceReference('encounter', $this->encounter->uuid),
            'requester' => $this->deviceReference('employee', $this->employee->uuid),
            'program' => $this->deviceReference('medical_program', self::PROGRAM),
            'based_on' => null,
        ]);
    }

    protected function answerWithPhone(): void
    {
        $this->answer(['*/authentication_methods*' => Http::response($this->eHealthBody([[
            'id' => '99999999-1111-4111-8111-111111111111', 'type' => 'OTP', 'phone_number' => '+380501112233',
        ]]))]);
    }

    protected function answer(array $answers = []): void
    {
        $this->fakeEHealth($answers + [
            '*/device_requests/prequalify' => Http::response(['data' => [[
                'program_id' => self::PROGRAM, 'program_name' => 'Тест-смужки', 'status' => 'VALID',
            ]]]),
            '*/device_requests' => Http::response(['data' => [
                'status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/jobs/synthetic-job']],
            ]], 202),
            '*/device_definitions/*' => Http::response(['data' => $this->deviceDefinitionResource()]),
            '*/device_definitions*' => Http::response($this->eHealthBody([$this->deviceDefinitionResource()])),
            '*' => Http::response($this->eHealthBody([])),
        ]);

        foreach ([DeviceDefinition::class, DeviceRequestApi::class] as $class) {
            $this->instance($class, $this->fakedDeviceApi($class));
        }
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
            'kind' => 'device_request', 'product_reference' => self::MODEL, 'quantity' => $quantity,
            'quantity_system' => 'device_unit', 'quantity_code' => 'piece', 'program' => self::PLAN_PROGRAM,
        ]);
    }

    protected function createEncounter(CarbonInterface $end): Encounter
    {
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'status' => 'active', 'name' => 'Епізод',
            'managing_organization_id' => Identifier::create(['value' => $this->legalEntity->uuid])->id,
        ]);
        $encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => EncounterStatus::FINISHED->value,
            'episode_id' => Identifier::create(['value' => $episode->uuid])->id,
            'performer_id' => Identifier::create(['value' => $this->employee->uuid])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
            'ehealth_inserted_at' => now(),
        ]);
        $encounter->period()->create(['start' => $end->copy()->subHour()->utc(), 'end' => $end->copy()->utc()]);

        return $encounter;
    }

    /**
     * Check the bodies eHealth checks and creates the device request with.
     */
    protected function assertSubmittedPayloads(): void
    {
        Http::assertSent(static function (Request $request): bool {
            if (!str_ends_with($request->url(), '/device_requests/prequalify')) {
                return false;
            }

            $deviceRequest = $request['device_request'];

            return $request['programs'][0]['identifier']['value'] === self::PROGRAM
                && array_intersect_key($deviceRequest, array_flip(['id', 'status', 'program'])) === []
                && $deviceRequest['code']['coding'][0] === ['system' => self::SYSTEM, 'code' => '30221']
                && $deviceRequest['quantity'] === ['value' => 100, 'system' => 'device_unit', 'code' => 'piece']
                && $deviceRequest['occurrence_period']['start'] === '2026-11-05T10:30:00Z'
                && $deviceRequest['inform_with'] === '99999999-1111-4111-8111-111111111111';
        });
        Http::assertSent(fn(Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/patients/' . $this->person->uuid . '/device_requests')
            && $request['signed_data'] === 'base64-signed-payload');
    }

    protected function assertNothingSubmitted(): void
    {
        Http::assertNotSent(static fn(Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/device_requests'));
    }
}
