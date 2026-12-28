<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Approval;
use App\Contracts\SignatureProvider;
use App\Livewire\CarePlan\Activity\CarePlanServiceActivity;
use App\Livewire\CarePlan\EncounterCarePlanCreate;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Repositories\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\BuildsCarePlanResponses;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

use Illuminate\Support\Str;

class CarePlanLifecycleTest extends TestCase
{
    use BuildsCarePlanResponses;
    use \Tests\Concerns\CreatesFhirCarePlans;

    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected function migrateDatabases()
    {
        $this->artisan('migrate:fresh', [
            '--path' => [
                database_path('migrations'),
                database_path('migrations/install'),
                database_path('migrations/update/0_1'),
            ],
            '--realpath' => true,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockBasicDictionaries();
        \Illuminate\Support\Facades\Bus::fake();
        \Illuminate\Support\Facades\Notification::fake();

        config(['cipher.api.domain' => 'https://cipher.invalid']);
        \Illuminate\Support\Facades\Cache::put('knedp_certificate_authority', [], 60);

        // Setup initial data
        $this->person = Person::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'John',
            'last_name' => 'Doe',
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        $identifierId = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => (string) Str::uuid()])->id;
        $codingId = \App\Models\MedicalEvents\Sql\Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id;
        $ccId = \App\Models\MedicalEvents\Sql\CodeableConcept::create()->id;

        $this->encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => 'finished',
            'episode_id' => $identifierId,
            'class_id' => $codingId,
            'type_id' => $ccId,
            'ehealth_inserted_at' => now(),
        ]);

        $conditionIdentifier = \App\Models\MedicalEvents\Sql\Identifier::create([
            'value' => (string) Str::uuid()
        ]);
        $conditionCc = \App\Models\MedicalEvents\Sql\CodeableConcept::create();
        $conditionCc->save();

        $conditionCoding = new \App\Models\MedicalEvents\Sql\Coding();
        $conditionCoding->code = 'D02';
        $conditionCoding->system = 'eHealth/ICPC2/condition_codes';
        $conditionCoding->codeable_type = \App\Models\MedicalEvents\Sql\CodeableConcept::class;
        $conditionCoding->codeable_id = $conditionCc->id;
        $conditionCoding->save();

        $condition = \App\Models\MedicalEvents\Sql\Condition::create([
            'uuid' => $conditionIdentifier->value,
            'person_id' => $this->person->id,
            'primary_source' => true,
            'clinical_status' => \App\Enums\Person\ConditionClinicalStatus::ACTIVE,
            'verification_status' => \App\Enums\Person\ConditionVerificationStatus::CONFIRMED,
            'code_id' => $conditionCc->id,
            'context_id' => $identifierId,
            'onset_date' => now(),
        ]);

        $diagnosisRole = \App\Repositories\MedicalEvents\Repository::codeableConcept()->store([
            'coding' => [['system' => 'eHealth/diagnosis_roles', 'code' => 'primary']],
        ]);
        \App\Models\MedicalEvents\Sql\EncounterDiagnose::create([
            'encounter_id' => $this->encounter->id,
            'condition_id' => $conditionIdentifier->id,
            'role_id' => $diagnosisRole->id,
            'rank' => 1
        ]);

        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = \App\Models\LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $legalEntity);

        $this->party = \App\Models\Relations\Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'House',
            'last_name' => 'Doctor',
            'tax_id' => '1234567890',
            'birth_date' => '1970-01-01',
            'gender' => 'MALE',
        ]);

        $this->user = \App\Models\User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'house' . Str::random(5) . '@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'party_id' => $this->party->id,
        ]);

        $this->employee = \App\Models\Employee\Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Dr. House',
            'employee_type' => \App\Enums\User\Role::DOCTOR->value,
            'status' => \App\Enums\Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $this->user->id,
            'party_id' => $this->party->id,
        ]);

        $this->user->employees()->attach($this->employee->id);

        if (config('permission.teams')) {
            setPermissionsTeamId($legalEntity->id);
        }

        $this->grantMedicalEventAbilities($this->user);
    }

    public function test_terms_of_service_follow_the_class_of_the_encounter(): void
    {
        $this->actingAs($this->user);
        $this->mock(SignatureProvider::class)->shouldReceive('getCertificateAuthorities')->andReturn([]);

        Livewire::test(EncounterCarePlanCreate::class, $this->createPageParameters())
            ->assertSet('form.termsOfService', 'OUTPATIENT');

        $inpatient = \App\Models\MedicalEvents\Sql\Coding::create(['code' => 'INPATIENT', 'system' => 'eHealth/encounter_classes']);
        $this->encounter->update(['class_id' => $inpatient->id]);

        Livewire::test(EncounterCarePlanCreate::class, $this->createPageParameters())
            ->assertSet('form.termsOfService', 'INPATIENT');
    }

    public function test_category_mismatch_is_rejected_before_saving_and_before_signing(): void
    {
        $this->actingAs($this->user);
        $signature = $this->mock(SignatureProvider::class);
        $signature->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $signature->shouldNotReceive('signData');
        $this->mock(\App\Classes\eHealth\Api\CarePlan::class)->shouldNotReceive('create');

        Livewire::test(EncounterCarePlanCreate::class, $this->createPageParameters())
            ->assertSet('form.category', 'class_18')
            ->assertSet('form.allowedCategories', ['class_18'])
            ->set('form.title', 'Invalid category plan')
            ->set('form.category', 'class_1')
            ->call('save')->assertHasErrors(['form.category'])
            ->assertSet('showSignatureModal', false)
            ->set('form.knedp', 'test-authority')
            ->call('sign', base64_encode('key-container'), 'test-password')->assertHasErrors(['form.category'])
            ->assertSet('showSignatureModal', false);

        $this->assertSame(0, CarePlan::wherePersonId($this->person->id)->count());
    }

    /**
     * @return array{legalEntity: \App\Models\LegalEntity, person: Person, preperson: null, encounter: Encounter}
     */
    private function createPageParameters(): array
    {
        return [
            'legalEntity' => legalEntity(),
            'person' => $this->person,
            'preperson' => null,
            'encounter' => $this->encounter->fresh(),
        ];
    }

    public function test_full_care_plan_lifecycle_flow(): void
    {
        $this->actingAs($this->user);
        $carePlanUuid = (string) Str::uuid();
        $approvalUuid = (string) Str::uuid();
        $activityUuid = (string) Str::uuid();
        $approvalId = (string) Str::uuid(); // Use different ID for internal approval ID if needed

        $mockCarePlanApi = Mockery::mock(\App\Classes\eHealth\Api\CarePlan::class)->makePartial();
        $mockApprovalApi = Mockery::mock(\App\Classes\eHealth\Api\Approval::class);
        $mockPatientApi = Mockery::mock(\App\Classes\eHealth\Api\Person::class);
        $mockJobApi = Mockery::mock(\App\Classes\eHealth\Api\Job::class);
        $mockJobApi->shouldReceive('withToken')->andReturnSelf();
        $mockActivityApi = Mockery::mock(\App\Classes\eHealth\Api\CarePlanActivity::class)->makePartial();
        $mockSignatureService = Mockery::mock(SignatureProvider::class);

        // Bind mocks to container
        $this->instance(\App\Classes\eHealth\Api\CarePlan::class, $mockCarePlanApi);
        $this->instance(\App\Classes\eHealth\Api\Approval::class, $mockApprovalApi);
        $this->instance(\App\Classes\eHealth\Api\Person::class, $mockPatientApi);
        $this->instance(\App\Classes\eHealth\Api\Job::class, $mockJobApi);
        $this->instance(\App\Classes\eHealth\Api\CarePlanActivity::class, $mockActivityApi);
        $this->instance(SignatureProvider::class, $mockSignatureService);

        // Mock signature
        $mockSignatureService->shouldReceive('signData')->andReturn('mock-base64-signature');
        $mockSignatureService->shouldReceive('getCertificateAuthorities')->andReturn([]);

        // 1. Mock Care Plan Creation
        $cpCreateResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $cpCreateResponse->shouldReceive('getData', 'validate')->andReturn(['job_id' => 'job-123']);
        $cpCreateResponse->shouldReceive('getStatusCode')->andReturn(202);
        $mockCarePlanApi->shouldReceive('create')->andReturn($cpCreateResponse);

        // Mock Job Details
        $jobResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $jobResponse->shouldReceive('getStatusCode')->andReturn(200);
        $jobResponse->shouldReceive('json')->andReturn([]);
        $jobResponse->shouldReceive('isNotLast')->andReturn(false);
        $jobResponse->shouldReceive('getData', 'validate')->andReturn([
            'status' => 'processed',
            'id' => $carePlanUuid,
            'result' => [
                'id' => $carePlanUuid,
                'status' => 'active'
            ]
        ]);
        $mockJobApi->shouldReceive('getDetails')->andReturn($jobResponse);

        // 2. Mock Approval Flow
        $approvalCreateResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $approvalCreateResponse->shouldReceive('getData', 'validate')->andReturn(['id' => $approvalUuid, 'status' => 'NEW']);
        $approvalCreateResponse->shouldReceive('getStatusCode')->andReturn(201);
        $mockApprovalApi->shouldReceive('createApproval')->andReturn($approvalCreateResponse);

        $approvalVerifyResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $approvalVerifyResponse->shouldReceive('getData', 'validate')->andReturn(['id' => $approvalUuid, 'status' => 'GRANTED']);
        $approvalVerifyResponse->shouldReceive('getStatusCode')->andReturn(200);
        $mockApprovalApi->shouldReceive('verify')->andReturn($approvalVerifyResponse);

        $approvalsResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $approvalsResponse->shouldReceive('getData', 'validate')->andReturn([
            [
                'id' => $approvalUuid,
                'status' => 'NEW',
                'reason' => 'treatment_plan',
                'granted_to' => ['identifier' => ['value' => $this->employee->uuid]],
            ]
        ]);
        $approvalsResponse->shouldReceive('getStatusCode')->andReturn(200);
        $mockApprovalApi->shouldReceive('getMany')->andReturn($approvalsResponse);

        // Mock auth methods
        $authResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $authResponse->shouldReceive('getData', 'validate')->andReturn([
            [
                'id' => 'otp-uuid',
                'type' => \App\Enums\Person\AuthenticationMethod::OTP->value,
                'phone_number' => '+380991112233'
            ]
        ]);
        $authResponse->shouldReceive('getStatusCode')->andReturn(200);
        $mockPatientApi->shouldReceive('getAuthMethods')->andReturn($authResponse);

        // 3. Create the care plan from the encounter
        $component = Livewire::test(EncounterCarePlanCreate::class, $this->createPageParameters())
            ->set('form.title', 'Test Plan')
            ->set('form.category', 'class_18')
            ->set('form.periodStart', now()->format('d.m.Y'))
            ->set('form.knedp', '1.2.3.4')
            ->call('sign', base64_encode('key-container'), 'secret')
            ->assertHasNoErrors();
        $carePlanUuid = $component->get('form.uuid');

        // Verify Care Plan is in DB
        $carePlan = CarePlan::where('uuid', $carePlanUuid)->first();

        $this->assertFhirCarePlanStored([
            'uuid' => $carePlanUuid,
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'terms_of_service' => 'OUTPATIENT',
        ]);

        $carePlan = CarePlan::where('uuid', $carePlanUuid)->first();

        $submission = $carePlan->ehealthLinks()->latest('id')->firstOrFail();
        $this->assertSame('draft', $carePlan->status);
        $this->assertSame('PENDING', $submission->status);
        \App\Jobs\RemoteEHealthLinksProcessing::finishSubmission($submission, [
            'status' => 'processed',
            'result' => $this->carePlanDetails([...Repository::carePlan()->getResource($carePlan->id), 'status' => 'active']),
        ], $this->user);
        $carePlan->refresh();
        $this->grantCarePlanWriteApproval($carePlan, $this->employee);

        // 4. Test CarePlanShow - Adding Activity
        Cache::put(ServiceDictionary::KEY, [[
            'id' => '4fbe6a29-5ffb-4bde-be83-7c968ee12e25', 'code' => 'A01001', 'name' => 'Консультація',
            'is_active' => true, 'request_allowed' => true, 'services' => [],
        ]], now()->addDay());
        Cache::put(ServiceDictionary::KEY . ':fresh', true, now()->addDay());
        Cache::put(MedicalProgramDictionary::KEY, [], now()->addDay());
        Cache::put(MedicalProgramDictionary::KEY . ':fresh', true, now()->addDay());

        Livewire::test(CarePlanServiceActivity::class, ['carePlanId' => $carePlan->id])
            ->dispatch('create-care-plan-service-activity')
            ->dispatch('care-plan-service-selected', service: ['id' => '4fbe6a29-5ffb-4bde-be83-7c968ee12e25'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFhirActivityStored([
            'care_plan_id' => $carePlan->id,
            'status' => 'draft',
        ]);

        $activity = CarePlanActivity::where('care_plan_id', $carePlan->id)->first();
        $activityUuid = $activity->uuid;

        // 5. Test CarePlanShow - Signing Activity & Auto-Activation
        $activitySignResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $activitySignResponse->shouldReceive('getData', 'validate')->andReturn(['id' => $activityUuid, 'status' => 'scheduled']);
        $activitySignResponse->shouldReceive('getStatusCode')->andReturn(200);
        $mockActivityApi->shouldReceive('create')->once()->andReturn($activitySignResponse);

        $activitySummaryResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $activitySummaryResponse->shouldReceive('getData', 'validate')->andReturn(['data' => []]);
        $activitySummaryResponse->shouldReceive('getStatusCode')->andReturn(200);
        $mockActivityApi->shouldReceive('getSummary')->andReturn($activitySummaryResponse);

        // The plan eHealth returns after signing is now ACTIVE
        $planResource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);
        $detailsResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $detailsResponse->shouldReceive('validate')->andReturn($this->carePlanDetails([...$planResource, 'id' => $carePlanUuid, 'status' => 'active']));
        $mockCarePlanApi->shouldReceive('getDetails')->once()->andReturn($detailsResponse);

        Livewire::test(\App\Livewire\CarePlan\Activity\CarePlanActivitySubmission::class, ['carePlanId' => $carePlan->id])
            ->call('open', $activity->id)
            ->set('form.knedp', '1.2.3.4')
            ->call('sign', base64_encode('key-container'), 'secret')
            ->assertHasNoErrors();

        // Verify Activity is now SIGNED in local DB
        $this->assertFhirActivityStored([
            'uuid' => $activityUuid,
            'id' => $activity->id,
            'status' => 'scheduled',
        ]);

        // Verify Plan is now ACTIVE in local DB
        $this->assertFhirCarePlanStored([
            'id' => $carePlan->id,
            'status' => 'active',
        ]);
    }

    public function test_local_persistence_and_payload_formatting_without_instantiates_protocol(): void
    {
        $this->actingAs($this->user);
        $carePlanUuid = (string) Str::uuid();

        $mockCarePlanApi = Mockery::mock(\App\Classes\eHealth\Api\CarePlan::class)->makePartial();
        $mockApprovalApi = Mockery::mock(\App\Classes\eHealth\Api\Approval::class);
        $mockPatientApi = Mockery::mock(\App\Classes\eHealth\Api\Person::class);
        $mockJobApi = Mockery::mock(\App\Classes\eHealth\Api\Job::class);
        $mockJobApi->shouldReceive('withToken')->andReturnSelf();
        $mockSignatureService = Mockery::mock(SignatureProvider::class);

        $this->instance(\App\Classes\eHealth\Api\CarePlan::class, $mockCarePlanApi);
        $this->instance(\App\Classes\eHealth\Api\Approval::class, $mockApprovalApi);
        $this->instance(\App\Classes\eHealth\Api\Person::class, $mockPatientApi);
        $this->instance(\App\Classes\eHealth\Api\Job::class, $mockJobApi);
        $this->instance(SignatureProvider::class, $mockSignatureService);

        $capturedPayload = null;
        $mockSignatureService->shouldReceive('signData')
            ->andReturnUsing(function ($payload) use (&$capturedPayload) {
                $capturedPayload = $payload;

                return 'mock-base64-signature';
            });
        $mockSignatureService->shouldReceive('getCertificateAuthorities')->andReturn([]);

        $cpCreateResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $cpCreateResponse->shouldReceive('getData', 'validate')->andReturn(['job_id' => 'job-123']);
        $cpCreateResponse->shouldReceive('getStatusCode')->andReturn(202);
        $mockCarePlanApi->shouldReceive('create')->andReturn($cpCreateResponse);

        $jobResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $jobResponse->shouldReceive('getStatusCode')->andReturn(200);
        $jobResponse->shouldReceive('json')->andReturn([]);
        $jobResponse->shouldReceive('isNotLast')->andReturn(false);
        $jobResponse->shouldReceive('getData', 'validate')->andReturn([
            'status' => 'processed',
            'id' => $carePlanUuid,
            'result' => [
                'id' => $carePlanUuid,
                'status' => 'active'
            ]
        ]);
        $mockJobApi->shouldReceive('getDetails')->andReturn($jobResponse);

        $authResponse = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $authResponse->shouldReceive('getData', 'validate')->andReturn([]);
        $authResponse->shouldReceive('getStatusCode')->andReturn(200);
        $mockPatientApi->shouldReceive('getAuthMethods')->andReturn($authResponse);

        // 1. Test Save Draft on Create Component
        Livewire::test(EncounterCarePlanCreate::class, $this->createPageParameters())
            ->set('form.title', 'Draft Plan')
            ->set('form.category', 'class_18')
            ->set('form.context', 'context-value')
            ->set('form.description', 'My Description')
            ->set('form.note', 'My Note')
            ->set('form.periodStart', now()->format('d.m.Y'))
            ->call('save')
            ->assertHasNoErrors();

        // Check local draft is persisted with terms_of_service
        $this->assertFhirCarePlanStored([
            'title' => 'Draft Plan',
            'status' => 'draft',
            'context' => 'context-value',
            'terms_of_service' => 'OUTPATIENT',
            'description' => 'My Description',
            'note' => 'My Note',
        ]);

        $draft = CarePlan::where('title', 'Draft Plan')->firstOrFail();

        // 2. Test Sign on Create Component
        $component = Livewire::test(EncounterCarePlanCreate::class, $this->createPageParameters())
            ->set('form.title', 'Signed Plan')
            ->set('form.category', 'class_18')
            ->set('form.context', 'context-value')
            ->set('form.description', 'My Description')
            ->set('form.note', 'My Note')
            ->set('form.periodStart', now()->format('d.m.Y'))
            ->set('form.knedp', '1.2.3.4')
            ->call('sign', base64_encode('key-container'), 'secret')
            ->assertHasNoErrors();
        $carePlanUuid = $component->get('form.uuid');

        // Check payload did NOT contain instantiates_protocol
        $this->assertNotNull($capturedPayload);
        $this->assertFalse(array_key_exists('instantiates_protocol', $capturedPayload));
        $this->assertStringNotContainsString('"instantiates_protocol"', json_encode($capturedPayload));

        $submitted = CarePlan::whereUuid($carePlanUuid)->firstOrFail();
        $this->assertSame('draft', $submitted->status);
        $submission = $submitted->ehealthLinks()->latest('id')->firstOrFail();
        $this->assertSame('PENDING', $submission->status);
        \App\Jobs\RemoteEHealthLinksProcessing::finishSubmission($submission, [
            'status' => 'processed',
            'result' => $this->carePlanDetails([...Repository::carePlan()->getResource($submitted->id), 'status' => 'active']),
        ], $this->user);

        // Check signed Care Plan is in DB with all fields persisted locally
        $this->assertFhirCarePlanStored([
            'uuid' => $carePlanUuid,
            'status' => 'active',
            'context' => 'context-value',
            'terms_of_service' => 'OUTPATIENT',
            'description' => 'My Description',
            'note' => 'My Note',
        ]);

        // 3. Test Save Draft on Update Component
        Livewire::test(\App\Livewire\CarePlan\CarePlanEdit::class, [
            'legalEntity' => \App\Models\LegalEntity::first(),
            'carePlan' => $draft,
        ])
            ->set('form.title', 'Updated Draft Plan')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertFhirCarePlanStored([
            'id' => $draft->id,
            'title' => 'Updated Draft Plan',
            'terms_of_service' => 'OUTPATIENT',
        ]);

        // 4. Test Sign on Update Component
        $capturedPayload = null;
        Livewire::test(\App\Livewire\CarePlan\CarePlanEdit::class, [
            'legalEntity' => \App\Models\LegalEntity::first(),
            'carePlan' => $draft,
        ])
            ->set('form.title', 'Signed Updated Plan')
            ->set('form.knedp', '1.2.3.4')
            ->call('sign', base64_encode('key-container'), 'secret')
            ->assertHasNoErrors();

        // Check payload did NOT contain instantiates_protocol
        $this->assertNotNull($capturedPayload);
        $this->assertFalse(array_key_exists('instantiates_protocol', $capturedPayload));

        // Check updated Care Plan is in DB with all fields updated locally
        $this->assertFhirCarePlanStored([
            'id' => $draft->id,
            'title' => 'Signed Updated Plan',
            'terms_of_service' => 'OUTPATIENT',
        ]);
    }

    public function test_device_activity_opens_request_form_with_patient_plan_and_activity_context(): void
    {
        $this->actingAs($this->user);

        $deviceUuid = '0fa1e6cd-7066-4881-92a5-6d747a1128f7';
        $programId = '85953838-1834-4ed6-8bf4-3f83057380ec';

        $carePlan = $this->createFhirCarePlan([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->employee->legal_entity_id,
            'period_start' => now()->format('Y-m-d'),
            'title' => 'Device Request Plan',
            'status' => 'active',
        ]);
        $this->grantCarePlanWriteApproval($carePlan, $this->employee);

        $activity = $this->createFhirCarePlanActivity([
            'uuid' => (string) Str::uuid(),
            'care_plan_id' => $carePlan->id,
            'author_id' => $this->employee->id,
            'status' => 'scheduled',
            'kind' => 'device_request',
            'product_reference' => $deviceUuid,
            'quantity' => 100,
            'program' => $programId,
            'scheduled_period_start' => now(),
            'scheduled_period_end' => now()->addDays(30),
        ]);

        Livewire::test(\App\Livewire\CarePlan\CarePlanShow::class, ['carePlan' => $carePlan->fresh()])
            ->assertSee(route('persons.device-requests.create', [
                'legalEntity' => legalEntity(), 'person' => $this->person, 'activity' => $activity->id,
            ]), false);
    }
}
