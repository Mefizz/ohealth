<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Classes\eHealth\Api\Patient\ServiceRequest as PatientServiceRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Enums\JobStatus;
use App\Enums\ProgramQualificationStatus;
use App\Livewire\ServiceRequest\EncounterServiceRequest;
use App\Livewire\ServiceRequest\ServiceRequestCompletion;
use App\Livewire\ServiceRequest\ServiceRequestSelection;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Services\MedicalEvents\ReferralRequestLifecycleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use ReflectionMethod;
use Tests\Concerns\BuildsServiceRequestResponses;
use Tests\TestCase;
use Tests\Support\ServiceRequestIndexFixture;
use App\Policies\EncounterPolicy;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Auth\Access\Response;

class ReferralExecutorPhase4Test extends TestCase
{
    use BuildsServiceRequestResponses;
    use DatabaseTransactions;

    public function test_search_results_display_initials_age_and_priority_for_both_program_states(): void
    {
        $this->actingAs($this->user);
        $rows = [];
        foreach (['new' => 'stat', 'in_progress' => 'routine'] as $state => $priority) {
            $rows[] = [
                'id' => (string) Str::uuid(), 'status' => 'active', 'priority' => $priority,
                'program_processing_status' => $state,
                'category' => ['coding' => [['code' => 'counselling']]],
                'identity' => ['last_name' => 'Тестовий', 'first_name' => 'Андрій', 'second_name' => 'Іванович', 'age' => 0],
            ];
        }
        Livewire::test(ServiceRequestIndexFixture::class)
            ->set('hasSearched', true)->call('seedResults', $rows)
            ->assertSee('Тестовий А. І.')->assertSee('0 повних років')
            ->assertSee(__('referrals.priorities.stat'))->assertSee(__('referrals.priorities.routine'));
    }

    protected User $user;

    protected LegalEntity $legalEntity;

    protected Employee $employee;

    protected Person $person;

    protected function migrateDatabases(): void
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

        $party = \App\Models\Relations\Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Іван',
            'last_name' => 'Петренко',
            'tax_id' => '9876543210',
            'birth_date' => '1980-08-08',
            'gender' => 'MALE',
        ]);

        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'ref_p4_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $this->legalEntity);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Д-р Іван Петренко',
            'employee_type' => 'DOCTOR',
            'status' => 'APPROVED',
            'legal_entity_id' => $this->legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $this->user->id,
            'party_id' => $party->id,
        ]);
        $this->user->employees()->attach($this->employee->id);

        $this->grantMedicalEventAbilities($this->user);
        $this->actingAs($this->user);

        $this->person = Person::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Олена',
            'last_name' => 'Коваль',
            'birth_date' => '1990-01-01',
            'gender' => 'FEMALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        foreach ([ServiceDictionary::KEY, MedicalProgramDictionary::KEY] as $key) {
            Cache::forever($key, []);
            Cache::forever($key.':fresh', true);
        }

        Cache::forever(BasicDictionary::KEY, [
            ['name' => 'eHealth/encounter_classes', 'values' => [['code' => 'AMB', 'description' => 'Ambulatory']]],
            ['name' => 'eHealth/encounter_types', 'values' => [['code' => 'AMB', 'description' => 'Ambulatory']]],
        ]);
        Cache::forever(BasicDictionary::KEY.':fresh', true);
        $this->partialMock(EncounterPolicy::class)->shouldReceive('view')->andReturn(Response::allow());

        $patientApi = Mockery::mock(PatientServiceRequestApi::class)->makePartial();
        $patientApi->shouldReceive('getById')->andReturnUsing(function (string $patientUuid, string $uuid): EHealthResponse {
            $record = ServiceRequestRequest::where('uuid', $uuid)->firstOrFail();

            return $this->remoteResponse($this->remoteReferral($record));
        })->byDefault();
        $this->instance(PatientServiceRequestApi::class, $patientApi);
    }

    public function test_care_plan_scope_uses_the_typed_collection_and_keeps_legacy_access(): void
    {
        $organization = Identifier::create(['value' => $this->legalEntity->uuid]);
        $plan = \App\Models\CarePlan::create(['uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'author_id' => $this->employee->id, 'legal_entity_id' => $this->legalEntity->id, 'period_start' => '2026-10-01', 'title' => 'Synthetic scope plan', 'status' => 'active', 'managing_organization_id' => $organization->id]);
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')), true, flags: JSON_THROW_ON_ERROR);
        $resource['basedOn'][0]['identifier']['value'] = $plan->uuid;
        $repo = app(\App\Repositories\MedicalEvents\ServiceRequestRequestRepository::class);
        $record = $repo->storeResource($resource, $this->person->id);
        $this->assertTrue(ServiceRequestRequest::basedOnCarePlanOfLegalEntity($this->person)->whereKey($record->id)->exists());
        $resource['basedOn'][0]['identifier']['type']['coding'][0]['code'] = 'encounter';
        $repo->storeResource($resource, $this->person->id);
        $this->assertFalse(ServiceRequestRequest::basedOnCarePlanOfLegalEntity($this->person)->whereKey($record->id)->exists());
        $legacy = $this->createActiveReferral();
        $legacy->forceFill(['basedOnId' => Identifier::create(['value' => $plan->uuid])->id])->save();
        $this->assertTrue(ServiceRequestRequest::basedOnCarePlanOfLegalEntity($this->person)->whereKey($legacy->id)->exists());
    }

    public function test_qualify_sends_a_medical_program_identifier_before_use(): void
    {
        $record = $this->createActiveReferral();
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()->ordered()->with($record->uuid, [
            'programs' => [[
                'identifier' => [
                    'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'medical_program']]],
                    'value' => $record->programId,
                ],
            ]],
        ])->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->ordered()->andReturn($this->remoteResponse(['status' => 'active']));

        $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('selectedId', $record->uuid)
            ->assertDispatched('service-request-selected', uuid: $record->uuid);

        $this->assertSame('in_progress', $record->fresh()->status);
    }

    public function test_already_used_by_our_facility_skips_qualify_and_use_even_with_stale_local_status(): void
    {
        $record = $this->createActiveReferral();
        $remote = $this->remoteReferral($record, [
            'program_processing_status' => 'in_progress',
            'used_by_legal_entity' => ['identifier' => ['value' => $this->legalEntity->uuid]],
        ]);
        app(PatientServiceRequestApi::class)->shouldReceive('getById')->once()->andReturn($this->remoteResponse($remote));
        $api = app(PatientServiceRequestApi::class);
        $api->shouldNotReceive('qualify', 'process');

        $this->selectionComponent()->call('select', $record->uuid)->assertSet('selectedId', $record->uuid);

        $this->assertSame('in_progress', $record->fresh()->status);
    }

    public function test_another_facility_is_not_treated_as_already_prepared(): void
    {
        $record = $this->createActiveReferral();
        $record->update(['status' => 'in_progress']);
        app(PatientServiceRequestApi::class)->shouldReceive('getById')->once()->andReturn($this->remoteResponse(
            $this->remoteReferral($record, [
                'program_processing_status' => 'in_progress',
                'used_by_legal_entity' => ['identifier' => ['value' => (string) Str::uuid()]],
            ])
        ));
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->andThrow(new EHealthValidationException([
            'error' => ['message' => 'Reuse is temporarily blocked'],
        ]));

        $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSet('pendingId', null)
            ->assertNotDispatched('service-request-selected');
    }

    public function test_terminal_remote_referral_is_rejected_before_any_mutation(): void
    {
        $record = $this->createActiveReferral();
        app(PatientServiceRequestApi::class)->shouldReceive('getById')->once()->andReturn($this->remoteResponse(
            $this->remoteReferral($record, ['status' => 'recalled'])
        ));
        $api = app(PatientServiceRequestApi::class);
        $api->shouldNotReceive('qualify', 'process');

        $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSee(__('referrals.messages.action_unavailable'));
    }

    public function test_remote_patient_mismatch_is_rejected_before_any_mutation(): void
    {
        $record = $this->createActiveReferral();
        app(PatientServiceRequestApi::class)->shouldReceive('getById')->once()->andReturn($this->remoteResponse(
            $this->remoteReferral($record, ['subject' => ['identifier' => ['value' => (string) Str::uuid()]]])
        ));
        $api = app(PatientServiceRequestApi::class);
        $api->shouldNotReceive('qualify', 'process');

        $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSee(__('referrals.messages.operation_failed'));
    }

    public function test_service_request_that_is_not_offered_is_not_requested_from_ehealth(): void
    {
        $record = $this->createActiveReferral();
        app(PatientServiceRequestApi::class)->shouldNotReceive('getById');

        Livewire::test(ServiceRequestSelection::class, ['personId' => $this->person->id])
            ->call('select', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSee(__('encounters.messages.referral_not_found'));
    }

    private function createActiveReferral(): ServiceRequestRequest
    {
        return ServiceRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'employee_id' => $this->employee->id,
            'person_id' => $this->person->id, 'status' => 'active', 'request_number' => '0000-1111-2222-3333',
            'service_id' => '59300-00', 'quantity' => 1, 'program_id' => (string) Str::uuid(),
        ]);
    }

    public function test_encounter_selection_prepares_once_and_repeated_selection_does_not_use_again(): void
    {
        $this->actingAs($this->user);
        $record = $this->createActiveReferral();
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->andReturn($this->remoteResponse(['status' => 'active']));
        app(PatientServiceRequestApi::class)->shouldReceive('getById')->twice()->andReturn(
            $this->remoteResponse($this->remoteReferral($record)),
            $this->remoteResponse($this->remoteReferral($record, [
                'program_processing_status' => 'in_progress',
                'used_by_legal_entity' => ['identifier' => ['value' => $this->legalEntity->uuid]],
            ])),
        );

        $this->selectionComponent()
            ->call('select', $record->uuid)->assertSet('selectedId', $record->uuid)
            ->call('select', $record->uuid)->assertSet('selectedId', $record->uuid);

        $component = $this->encounterCreateComponent();
        $validated = ['encounter' => ['referralType' => 'electronic', 'referralNumber' => $record->uuid]];
        $method = new \ReflectionMethod($component, 'resolveAllReferrals');
        $method->invokeArgs($component, [&$validated, true]);
        $this->assertSame($record->uuid, $validated['encounter']['referralNumber']);
    }

    public function testEncounterSelectionWithoutUsePermissionShowsFeedbackBeforeSideEffects(): void
    {
        $this->user->revokePermissionTo('service_request:use');
        $this->actingAs($this->user);
        $record = $this->createActiveReferral();
        app(PatientServiceRequestApi::class)->shouldNotReceive('getById', 'process');

        $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSee(__('service-requests.policy.use'));

        $this->assertSame('active', $record->fresh()->status);
    }

    public function testRedeemModalAfterSignedEncounterCompletesWithoutRepeatingQualifyOrUse(): void
    {
        $this->actingAs($this->user);
        $record = $this->createActiveReferral();
        $encounter = $this->finishedEncounterForReferral($record);
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()->ordered()->with($record->uuid, [
            'programs' => [[
                'identifier' => [
                    'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'medical_program']]],
                    'value' => $record->programId,
                ],
            ]],
        ])->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->ordered()->andReturn($this->remoteResponse(['status' => 'active']));
        $api->shouldReceive('complete')->once()->ordered()->with($record->uuid, [
            'completed_with' => [
                'identifier' => [
                    'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'encounter']]],
                    'value' => $encounter->uuid,
                ],
            ],
        ])->andReturn($this->remoteResponse(['status' => 'completed']));
        app(PatientServiceRequestApi::class)->shouldReceive('getById')->once()
            ->with($this->person->uuid, $record->uuid)
            ->andReturn($this->remoteResponse($this->remoteReferral($record)));

        $this->selectionComponent()->call('select', $record->uuid)->assertSet('selectedId', $record->uuid);
        $this->assertSame('in_progress', $record->fresh()->status);

        // The async submission has been accepted; completion now runs on the encounter view.
        Livewire::test(EncounterServiceRequest::class, [
            'personId' => $this->person->id, 'encounterId' => $encounter->id,
        ])->call('openCompleteModal', $record->uuid)
            ->set('completionForm.resourceUuid', $encounter->uuid)
            ->call('confirmComplete')->assertSet('showCompleteModal', false)
            ->assertSee(__('referrals.messages.complete_success'));

        $this->assertSame('completed', $record->fresh()->status);
        $this->assertNull(session('error'));
    }

    public function testRedeemModalCannotPrepareAnUnconfirmedReferralAfterSigning(): void
    {
        $this->actingAs($this->user);
        $record = $this->createActiveReferral();
        $encounter = $this->finishedEncounterForReferral($record);
        $api = app(PatientServiceRequestApi::class);
        $api->shouldNotReceive('qualify', 'process', 'complete');
        app(PatientServiceRequestApi::class)->shouldNotReceive('getById');

        Livewire::test(EncounterServiceRequest::class, [
            'personId' => $this->person->id, 'encounterId' => $encounter->id,
        ])->call('openCompleteModal', $record->uuid)->assertSet('showCompleteModal', false)
            ->assertSee(__('referrals.messages.action_unavailable'));
        $this->assertSame('active', $record->fresh()->status);
    }

    public function test_failed_selection_clears_the_previous_one(): void
    {
        $this->actingAs($this->user);
        $first = $this->createActiveReferral();
        $second = $this->createActiveReferral();
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->twice()->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->with($first->uuid, Mockery::type('array'))
            ->andReturn($this->remoteResponse(['status' => 'active']));
        $api->shouldReceive('process')->once()->with($second->uuid, Mockery::type('array'))
            ->andThrow(new EHealthValidationException(['error' => ['message' => 'Not allowed']]));

        $this->selectionComponent()
            ->call('select', $first->uuid)->assertSet('selectedId', $first->uuid)
            ->call('select', $second->uuid)->assertSet('selectedId', null)->assertSet('pendingId', null);
    }

    public function test_selected_service_request_out_of_work_does_not_let_the_encounter_be_signed(): void
    {
        $record = $this->createActiveReferral();
        $component = $this->encounterCreateComponent();
        $component->selectReferral($record->uuid);
        $validated = ['encounter' => ['referralType' => 'electronic', 'referralNumber' => $record->requestNumber]];
        $method = new \ReflectionMethod($component, 'resolveAllReferrals');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $method->invokeArgs($component, [&$validated, true]);
    }

    public function test_selected_service_request_is_resolved_among_those_with_the_same_number(): void
    {
        $first = $this->createActiveReferral();
        $this->createActiveReferral();
        $component = $this->encounterCreateComponent();
        $component->selectReferral($first->uuid);
        $validated = ['encounter' => ['referralType' => 'electronic', 'referralNumber' => $first->requestNumber]];

        (new ReflectionMethod($component, 'resolveAllReferrals'))->invokeArgs($component, [&$validated]);

        $this->assertSame($first->uuid, $validated['encounter']['referralNumber']);
    }

    public function testPackageWithoutElectronicReferralKeepsItsUnrelatedClinicalFields(): void
    {
        $component = $this->encounterCreateComponent();
        $method = new ReflectionMethod($component, 'resolveAllReferrals');

        foreach ([[], ['referralType' => 'paper', 'referralNumber' => 'Paper referral']] as $referral) {
            $validated = [
                'encounter' => $referral + ['periodDate' => '09.11.2026'],
                'conditions' => [['code' => 'G44']],
                'procedures' => [['referralType' => 'paper', 'basedOnIdentifier' => 'Paper referral']],
            ];
            $expected = $validated;
            $method->invokeArgs($component, [&$validated, true]);

            $this->assertSame($expected, $validated);
        }
        app(PatientServiceRequestApi::class)->shouldNotHaveReceived('getById');
    }

    public function testProcedureReferralStillResolvesThroughTheSharedPackageLogic(): void
    {
        $record = $this->createActiveReferral();
        $component = $this->encounterCreateComponent();
        $validated = ['encounter' => [], 'procedures' => [[
            'referralType' => 'electronic', 'basedOnIdentifier' => $record->requestNumber,
        ]]];

        (new ReflectionMethod($component, 'resolveAllReferrals'))->invokeArgs($component, [&$validated, true]);

        $this->assertSame($record->uuid, $validated['procedures'][0]['basedOnIdentifier']);
        $this->assertSame([], $validated['encounter']);
        app(PatientServiceRequestApi::class)->shouldNotHaveReceived('getById');
    }

    public function test_local_referral_list_includes_in_progress_but_excludes_terminal_statuses(): void
    {
        $record = $this->createActiveReferral();
        $record->update(['status' => 'in_progress']);
        $terminal = $this->createActiveReferral();
        $terminal->update(['status' => 'completed']);

        $this->assertSame([$record->uuid], array_column($this->selectionComponent()->get('options'), 'id'));
    }

    public function testPastedNumberSearchesEhealthAndPreparesTheOnlyMatch(): void
    {
        $uuid = (string) Str::uuid();
        $resource = [...$this->fullReferralForNumber($uuid), 'programProcessingStatus' => 'new'];
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('searchForServiceRequestsByParams')->once()->with([
            'requisition' => '0000-1111-2222-3333', 'status' => 'active', 'page' => 1, 'page_size' => 100,
        ])->andReturn($this->remoteResponse($this->serviceRequestList([$resource])));
        $api->shouldReceive('getById')->once()->with($this->person->uuid, $uuid)
            ->andReturn($this->remoteResponse($this->serviceRequestDetails($resource)));
        $api->shouldReceive('qualify')->once()->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->andReturn($this->remoteResponse(['status' => 'active']));

        $this->selectionComponent()
            ->set('number', ' 0000111122223333 ')->call('search')
            ->assertSet('number', '0000-1111-2222-3333')
            ->assertSet('selectedId', $uuid)
            ->assertSet('options.0.identity', 'Тестовий А. І. 0 повних років');

        $validated = ['encounter' => ['referralType' => 'electronic', 'referralNumber' => '0000-1111-2222-3333']];
        $component = $this->encounterCreateComponent();
        (new ReflectionMethod($component, 'resolveAllReferrals'))->invokeArgs($component, [&$validated, true]);
        $this->assertSame($uuid, $validated['encounter']['referralNumber']);
    }

    public function testOneNumberWithSeveralReferralsRequiresAnExplicitChoice(): void
    {
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('searchForServiceRequestsByParams')->once()->andReturn($this->remoteResponse($this->serviceRequestList([
            [...$this->fullReferralForNumber((string) Str::uuid()), 'programProcessingStatus' => 'new'],
            [...$this->fullReferralForNumber((string) Str::uuid()), 'programProcessingStatus' => 'new'],
        ])));
        $api->shouldNotReceive('getById', 'qualify', 'process');

        $this->selectionComponent()
            ->set('number', '0000-1111-2222-3333')->call('search')
            ->assertCount('options', 2)
            ->assertSet('selectedId', null)
            ->assertSee(__('encounters.messages.referral_number_multiple'));
    }

    public function testReferralFromAnotherPatientIsNeverImportedOrPrepared(): void
    {
        $foreignUuid = (string) Str::uuid();
        $resource = $this->fullReferralForNumber($foreignUuid);
        $resource['subject']['identifier']['value'] = (string) Str::uuid();
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('searchForServiceRequestsByParams')->once()
            ->andReturn($this->remoteResponse($this->serviceRequestList([$resource])));
        $api->shouldNotReceive('getById', 'qualify', 'process');

        $this->selectionComponent()
            ->set('number', '0000-1111-2222-3333')->call('search')
            ->assertSet('options', [])
            ->assertHasErrors(['number']);

        $this->assertFalse(ServiceRequestRequest::whereUuid($foreignUuid)->exists());
    }

    public function testManualNumberDeniedBeforeSearchOrDatabaseChanges(): void
    {
        $this->user->revokePermissionTo('service_request:use');
        app(PatientServiceRequestApi::class)->shouldNotReceive('searchForServiceRequestsByParams', 'getById');

        $this->selectionComponent()
            ->set('number', '0000-1111-2222-3333')->call('search')
            ->assertSet('selectedId', null)
            ->assertSee(__('service-requests.policy.use'));
    }

    public function testAcceptedUseWaitsForConfirmationWithoutRepeatingTheMutation(): void
    {
        [$record, $link] = $this->referralWithPendingUse();
        app(PatientServiceRequestApi::class)->shouldNotReceive('getById', 'qualify', 'process');

        $component = $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('pendingId', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSee(__('encounters.messages.referral_use_pending'))
            ->call('checkPendingUse')
            ->assertSet('pendingId', $record->uuid);

        MedicalEventsRepository::serviceRequest()->finishSubmission($link, ['status' => 'processed', 'result' => ['status' => 'active']]);

        $component->call('checkPendingUse')
            ->assertSet('pendingId', null)
            ->assertSet('selectedId', $record->uuid)
            ->assertDispatched('service-request-selected', uuid: $record->uuid);
    }

    public function testRejectedAsyncUseLeavesNoSelection(): void
    {
        [$record, $link] = $this->referralWithPendingUse();
        $component = $this->selectionComponent()->call('select', $record->uuid);

        MedicalEventsRepository::serviceRequest()->finishSubmission($link, [
            'status' => 'failed', 'error' => ['message' => 'Synthetic rejected use'],
        ]);

        $component->call('checkPendingUse')
            ->assertSet('pendingId', null)
            ->assertSet('selectedId', null)
            ->assertNotDispatched('service-request-selected');
    }

    public function testRetryingTheNumberResumesAnExistingUseWithoutImportingOverItsPendingChanges(): void
    {
        [$record, $link] = $this->referralWithPendingUse();
        $resource = [...$this->fullReferralForNumber($record->uuid), 'programProcessingStatus' => 'new'];
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('searchForServiceRequestsByParams')->once()->andReturn($this->remoteResponse($this->serviceRequestList([$resource])));
        $api->shouldNotReceive('getById', 'qualify', 'process');

        $this->selectionComponent()
            ->set('number', '0000-1111-2222-3333')->call('search')
            ->assertSet('pendingId', $record->uuid)
            ->assertSet('selectedId', null);

        $this->assertSame(JobStatus::PENDING->value, $link->fresh()->status);
    }

    public function testUuidCannotBeMistakenForTheHumanReferralNumber(): void
    {
        app(PatientServiceRequestApi::class)->shouldNotReceive('searchForServiceRequestsByParams', 'getById');

        $this->selectionComponent()
            ->set('number', (string) Str::uuid())->call('search')
            ->assertHasErrors(['number' => 'max'])
            ->assertSee(__('encounters.messages.referral_number_invalid'));
    }

    public function testDropdownKeepsTheNumberSeparateFromUuidAndDisplaysServiceContext(): void
    {
        $resource = $this->fullReferralForNumber((string) Str::uuid());
        $record = MedicalEventsRepository::serviceRequest()->importResource($this->serviceRequestDetails($resource), $this->person->id);

        $option = $this->selectionComponent()->get('options.0');

        $this->assertSame('0000-1111-2222-3333', $option['requisition']);
        $this->assertSame($record->uuid, $option['id']);
        $this->assertNotEmpty($option['serviceName']);
        $this->assertNotEmpty($option['description']);
        $this->assertNotEmpty($option['programName']);
    }

    private function fullReferralForNumber(string $uuid): array
    {
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')), true, flags: JSON_THROW_ON_ERROR);
        $resource['id'] = $uuid;
        $resource['requisition'] = '0000-1111-2222-3333';
        $resource['subject']['identifier']['value'] = $this->person->uuid;
        $resource['identity'] = ['last_name' => 'Тестовий', 'first_name' => 'Андрій', 'second_name' => 'Іванович', 'age' => 0];

        return $resource;
    }

    private function encounterCreateComponent(): \App\Livewire\EncounterPackage\EncounterPackageCreate
    {
        $component = new \App\Livewire\EncounterPackage\EncounterPackageCreate();
        $component->form = new \App\Livewire\EncounterPackage\Forms\EncounterForm($component, 'form');
        $component->personId = $this->person->id;
        $component->patientUuid = $this->person->uuid;

        return $component;
    }

    /**
     * Field of the encounter form with the stored service requests of the patient offered.
     */
    private function selectionComponent(): Testable
    {
        return Livewire::test(ServiceRequestSelection::class, ['personId' => $this->person->id])->call('loadOptions');
    }

    /**
     * Stored service request with the submission that takes it into work.
     *
     * @return array{ServiceRequestRequest, EhealthLink}
     */
    private function referralWithPendingUse(): array
    {
        $repository = MedicalEventsRepository::serviceRequest();
        $record = $repository->importResource(
            $this->serviceRequestDetails($this->fullReferralForNumber((string) Str::uuid())),
            $this->person->id,
        );
        $link = $repository->beginSubmission(
            $record, ['programProcessingStatus' => 'in_progress'], 'service_request:use', ['execution' => true],
        );

        return [$record, $link];
    }

    private function remoteResponse(Collection|array $data): EHealthResponse
    {
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getStatusCode')->andReturn(200);
        $response->shouldReceive('validate')->andReturn($data);
        $response->shouldReceive('isNotLast')->andReturnFalse()->byDefault();

        return $response;
    }

    public function test_take_into_work_blocks_when_qualify_fails(): void
    {
        $referralUuid = (string) Str::uuid();
        $programId = (string) Str::uuid();

        ServiceRequestRequest::create([
            'uuid' => $referralUuid,
            'employee_id' => $this->employee->id,
            'person_id' => $this->person->id,
            'status' => 'active',
            'request_number' => '0000-1111-2222-3333',
            'service_id' => '59300-00',
            'quantity' => 1,
            'intent' => 'order',
            'program_id' => $programId,
            'priority' => 'routine',
        ]);

        $mockApi = app(PatientServiceRequestApi::class);
        $mockApi->shouldReceive('qualify')
            ->once()
            ->andThrow(new EHealthValidationException([
                'error' => ['message' => 'program not allowed'],
            ]));
        $mockApi->shouldReceive('process')->never();

        $this->selectionComponent()->call('select', $referralUuid)
            ->assertSet('selectedId', null)
            ->assertSet('pendingId', null);
    }

    public function test_take_into_work_blocks_when_qualify_returns_invalid(): void
    {
        $referralUuid = (string) Str::uuid();
        $programId = (string) Str::uuid();

        ServiceRequestRequest::create([
            'uuid' => $referralUuid,
            'employee_id' => $this->employee->id,
            'person_id' => $this->person->id,
            'status' => 'active',
            'request_number' => '0000-1111-2222-3333',
            'service_id' => '59300-00',
            'quantity' => 1,
            'intent' => 'order',
            'program_id' => $programId,
            'priority' => 'routine',
        ]);

        $mockApi = app(PatientServiceRequestApi::class);
        $qualifyResponse = $this->remoteResponse($this->qualifiedPrograms(ProgramQualificationStatus::INVALID, 'limit exceeded'));
        $mockApi->shouldReceive('qualify')
            ->once()
            ->andReturn($qualifyResponse);
        $mockApi->shouldReceive('process')->never();

        $this->selectionComponent()->call('select', $referralUuid)
            ->assertSet('selectedId', null)
            ->assertSet('pendingId', null)
            ->assertSee('limit exceeded');
    }

    public function test_recall_updates_local_status_to_recalled(): void
    {
        $referralUuid = (string) Str::uuid();

        ServiceRequestRequest::create([
            'uuid' => $referralUuid,
            'employee_id' => $this->employee->id,
            'person_id' => $this->person->id,
            'status' => 'active',
            'service_id' => '59300-00',
            'quantity' => 1,
            'intent' => 'order',
            'priority' => 'routine',
        ]);

        $recallResponse = Mockery::mock(EHealthResponse::class);
        $recallResponse->shouldReceive('getStatusCode')->andReturn(200);
        $recallResponse->shouldReceive('validate')->andReturn(['status' => 'recalled']);

        $mockPatientApi = Mockery::mock(PatientServiceRequestApi::class)->makePartial();
        $detail = json_decode(file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')), true, flags: JSON_THROW_ON_ERROR);
        $detail['id'] = $referralUuid;
        unset($detail['subject']);
        $detailResponse = Mockery::mock(EHealthResponse::class);
        $detailResponse->shouldReceive('validate')->once()->andReturn($this->serviceRequestDetails($detail));
        $mockPatientApi->shouldReceive('getById')->once()->with($this->person->uuid, $referralUuid)->andReturn($detailResponse);
        $mockPatientApi->shouldReceive('recall')
            ->once()
            ->with($this->person->uuid, $referralUuid, Mockery::on(static function (array $payload): bool {
                return ($payload['signed_data'] ?? '') === 'signed-payload' && !isset($payload['explanatory_letter']);
            }))
            ->andReturn($recallResponse);
        $this->app->instance(PatientServiceRequestApi::class, $mockPatientApi);

        $service = app(ReferralRequestLifecycleService::class);
        $result = $service->submitSignedRecall($this->person->uuid, $referralUuid, [
            'signed_data' => 'signed-payload',
            'explanatory_letter' => 'Пацієнт більше не потребує послуги',
        ]);

        $this->assertSame('recalled', $result['status']);
        $this->assertDatabaseHas('service_request_requests', [
            'uuid' => $referralUuid,
            'status' => 'recalled',
        ]);
    }

    public function test_complete_referral_rejects_another_patients_encounter(): void
    {
        $referralUuid = (string) Str::uuid();
        $encounterUuid = (string) Str::uuid();

        $stranger = Person::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Other',
            'last_name' => 'Patient',
            'birth_date' => '1992-01-01',
            'gender' => 'FEMALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        ServiceRequestRequest::create([
            'uuid' => $referralUuid,
            'employee_id' => $this->employee->id,
            'person_id' => $this->person->id,
            'status' => 'in_progress',
            'service_id' => '37003-00',
            'intent' => 'order',
        ]);

        $codingId = \App\Models\MedicalEvents\Sql\Coding::create([
            'code' => 'AMB',
            'system' => 'eHealth/encounter_classes',
        ])->id;
        $ccId = \App\Models\MedicalEvents\Sql\CodeableConcept::create()->id;
        $episodeId = Identifier::create(['value' => (string) Str::uuid()])->id;

        Encounter::create([
            'uuid' => $encounterUuid,
            'person_id' => $stranger->id,
            'status' => 'finished',
            'episode_id' => $episodeId,
            'class_id' => $codingId,
            'type_id' => $ccId,
            'ehealth_inserted_at' => now(),
        ]);

        $this->actingAs($this->user);
        app(PatientServiceRequestApi::class)->shouldNotReceive('complete');

        Livewire::test(ServiceRequestCompletion::class, ['personId' => $this->person->id])
            ->call('openCompleteModal', $referralUuid)
            ->set('completionForm.resourceUuid', $encounterUuid)
            ->call('confirmComplete')
            ->assertHasErrors(['completionForm.resourceUuid']);
    }

    public function test_referral_index_complete_requires_linked_encounter(): void
    {
        $this->actingAs($this->user);

        $referralUuid = (string) Str::uuid();
        $encounterUuid = (string) Str::uuid();

        $incoming = Identifier::create(['value' => $referralUuid]);

        $codingId = \App\Models\MedicalEvents\Sql\Coding::create([
            'code' => 'AMB',
            'system' => 'eHealth/encounter_classes',
        ])->id;
        $ccId = \App\Models\MedicalEvents\Sql\CodeableConcept::create()->id;
        $episodeId = Identifier::create(['value' => (string) Str::uuid()])->id;

        Encounter::create([
            'uuid' => $encounterUuid,
            'person_id' => $this->person->id,
            'status' => 'finished',
            'episode_id' => $episodeId,
            'class_id' => $codingId,
            'type_id' => $ccId,
            'incoming_referral_id' => $incoming->id,
            'ehealth_inserted_at' => now(),
        ]);

        $details = $this->serviceRequestDetails(array_replace($this->fullReferralForNumber($referralUuid), [
            'programProcessingStatus' => 'in_progress',
        ]));
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('getById')->once()->with($this->person->uuid, $referralUuid)->andReturn($this->remoteResponse($details));
        $api->shouldReceive('complete')
            ->once()
            ->with($referralUuid, ['completed_with' => ['identifier' => [
                'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'encounter']]],
                'value' => $encounterUuid,
            ]]])
            ->andReturn($this->remoteResponse($this->serviceRequestDetails(['id' => $referralUuid, 'status' => 'completed'])));

        Livewire::test(ServiceRequestIndexFixture::class)
            ->call('seedResults', [[
                'id' => $referralUuid,
                'status' => 'in_progress',
                'subject' => [
                    'identifier' => ['value' => $this->person->uuid],
                ],
            ]])
            ->call('openCompleteModal', $referralUuid)
            ->assertSet('showCompleteModal', true)
            ->assertSet('completionForm.resourceType', 'encounter')
            ->set('completionForm.resourceUuid', $encounterUuid)
            ->call('confirmComplete')
            ->assertSet('searchResults.0.status', 'completed')
            ->assertSee(__('referrals.messages.complete_success'))
            ->assertNotDispatched('notify');
    }

    public function test_service_request_is_taken_into_work_with_the_context_of_the_employee(): void
    {
        $record = $this->createActiveReferral();
        $reference = static fn (string $type, string $uuid): array => ['identifier' => [
            'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $type]]],
            'value' => $uuid,
        ]];
        $program = $reference('medical_program', $record->programId);
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()->ordered()->with($record->uuid, ['programs' => [$program]])
            ->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->ordered()->with($record->uuid, [
            'used_by_employee' => $reference('employee', $this->employee->uuid),
            'used_by_legal_entity' => $reference('legal_entity', $this->legalEntity->uuid),
            'program' => $program,
        ])->andReturn($this->remoteResponse($this->remoteReferral($record, ['program_processing_status' => 'in_progress'])));

        Livewire::test(ServiceRequestIndexFixture::class)
            ->call('seedResults', [$this->searchRow($record)])
            ->call('process', $record->uuid)
            ->assertSet('searchResults.0.status', 'in_progress')
            ->assertSee(__('referrals.messages.taken_into_work'));

        $this->assertSame('in_progress', $record->fresh()->status);
    }

    public function test_rejected_program_keeps_the_service_request_out_of_work_and_shows_the_reason(): void
    {
        $record = $this->createActiveReferral();
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()
            ->andReturn($this->remoteResponse($this->qualifiedPrograms(ProgramQualificationStatus::INVALID, 'limit exceeded')));
        $api->shouldNotReceive('process');

        Livewire::test(ServiceRequestIndexFixture::class)
            ->call('seedResults', [$this->searchRow($record)])
            ->call('process', $record->uuid)
            ->assertSet('searchResults.0.status', 'active')
            ->assertSee('limit exceeded');

        $this->assertSame('active', $record->fresh()->status);
    }

    private function searchRow(ServiceRequestRequest $record): array
    {
        return [
            'id' => $record->uuid,
            'status' => $record->status,
            'subject' => ['identifier' => ['value' => $this->person->uuid]],
        ];
    }

    public function test_search_results_translate_diagnostic_procedure_category(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ServiceRequestIndexFixture::class)
            ->set('hasSearched', true)
            ->call('seedResults', [[
                'id' => (string) Str::uuid(),
                'status' => 'active',
                'category' => [
                    'coding' => [['code' => 'diagnostic_procedure']],
                ],
            ]])
            ->assertSee(__('care-plan.referral_category.diagnostic_procedure'))
            ->assertDontSee('diagnostic_procedure');
    }

    public function test_complete_modal_uses_ukrainian_emz_type_labels(): void
    {
        $this->actingAs($this->user);

        Livewire::test(ServiceRequestIndexFixture::class)
            ->set('showCompleteModal', true)
            ->assertSee(__('care-plan.emz_type.encounter'))
            ->assertSee(__('care-plan.emz_type.procedure'))
            ->assertSee(__('care-plan.emz_type.diagnostic_report'))
            ->assertSee(__('care-plan.referral_complete_emz_empty'))
            ->assertDontSee('(encounter)')
            ->assertDontSee('incoming_referral');
    }

    public function test_mapper_includes_author_optional_fields(): void
    {
        $mapper = new ServiceRequestMapper();
        $authUuid = (string) Str::uuid();
        $conditionUuid = (string) Str::uuid();

        $payload = $mapper->toPrequalifyPayload(
            [
                'service_id' => '59300-00',
                'intent' => 'order',
                'category' => 'procedure',
                'quantity' => 1,
                'priority' => 'routine',
                'patient_instruction' => 'Підготуватися натще',
                'inform_with' => "{$authUuid}|OTP|+380501112233",
                'reason_reference' => [
                    ['type' => 'condition', 'uuid' => $conditionUuid],
                ],
            ],
            [
                'person_uuid' => $this->person->uuid,
                'employee_uuid' => $this->employee->uuid,
                'legal_entity_uuid' => $this->legalEntity->uuid,
                'encounter_uuid' => (string) Str::uuid(),
            ]
        );

        $sr = $payload['service_request'];
        $this->assertSame('Підготуватися натще', $sr['patient_instruction']);
        $this->assertSame(['auth_method_id' => $authUuid], $sr['inform_with']);
        $this->assertSame($conditionUuid, $sr['reason_reference'][0]['identifier']['value']);
        $this->assertSame('condition', $sr['reason_reference'][0]['identifier']['type']['coding'][0]['code']);
    }

    private function finishedEncounterForReferral(ServiceRequestRequest $record): Encounter
    {
        $class = \App\Models\MedicalEvents\Sql\Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes']);
        $type = \App\Models\MedicalEvents\Sql\CodeableConcept::create();
        $episode = Identifier::create(['value' => (string) Str::uuid()]);
        $incoming = Identifier::create(['value' => $record->uuid]);

        return Encounter::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id,
            'status' => 'finished', 'episode_id' => $episode->id,
            'class_id' => $class->id, 'type_id' => $type->id,
            'incoming_referral_id' => $incoming->id, 'ehealth_inserted_at' => now(),
        ]);
    }

    private function remoteReferral(ServiceRequestRequest $record, array $overrides = []): ServiceRequestDetails
    {
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/ServiceRequest/resource.json')), true, flags: JSON_THROW_ON_ERROR);
        $resource['id'] = $record->uuid;
        $resource['code']['identifier']['value'] = $record->serviceId;
        $resource['subject'] = ['identifier' => ['value' => $this->person->uuid, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'patient']]]]];
        $resource['program']['identifier']['value'] = $record->programId;
        $resource['requesterEmployee']['identifier']['value'] = $this->employee->uuid;
        $resource['requesterLegalEntity']['identifier']['value'] = $this->legalEntity->uuid;

        return $this->serviceRequestDetails(array_replace(\App\Core\Arr::toSnakeCase($resource), ['program_processing_status' => 'new'], $overrides));
    }

    public function test_refused_use_shows_the_details_of_the_validation_error(): void
    {
        $record = $this->createActiveReferral();
        $exception = new EHealthValidationException(['error' => [
            'type' => 'validation_failed', 'message' => 'Validation failed',
            'invalid' => [['entry' => 'used_by_division.identifier.value', 'rules' => [['description' => 'Synthetic unavailable division']]]],
        ]]);
        $api = app(PatientServiceRequestApi::class);
        $api->shouldReceive('qualify')->once()->andReturn($this->remoteResponse($this->qualifiedPrograms()));
        $api->shouldReceive('process')->once()->andThrow($exception);

        $this->selectionComponent()->call('select', $record->uuid)
            ->assertSet('selectedId', null)
            ->assertSet('pendingId', null)
            ->assertSee('Synthetic unavailable division');
    }
}
