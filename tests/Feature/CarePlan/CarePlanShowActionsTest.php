<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Approval as ApprovalApi;
use App\Classes\eHealth\Api\CarePlan as CarePlanApi;
use App\Classes\eHealth\Api\Patient\DeviceRequest as DeviceRequestApi;
use App\Classes\eHealth\Api\Person as PersonApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\CarePlanStatus;
use App\Enums\Person\ApprovalStatus;
use App\Enums\Person\DeviceRequestStatus;
use App\Enums\ResourceType;
use App\Enums\Status;
use App\Enums\User\Role;
use App\Livewire\CarePlan\Activity\CarePlanServiceActivity;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Livewire\CarePlan\CarePlanApprovals;
use App\Livewire\CarePlan\CarePlanShow;
use App\Livewire\DeviceRequestRequest\DeviceRequestRequestSubmission;
use App\Livewire\Dictionary\ServiceCatalog;
use App\Livewire\Person\Records\PatientApproval;
use App\Livewire\ServiceRequestRequest\CarePlanServiceRequestRequest;
use App\Livewire\ServiceRequestRequest\ServiceRequestRequestSubmission;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Permission;
use App\Models\Person\Person;
use App\Models\Relations\Party;
use App\Models\Role as RoleModel;
use App\Models\User;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\DictionaryManager;
use App\Services\MedicalEvents\PatientApprovalService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Bus\PendingBatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\Concerns\BuildsServiceRequestResponses;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class CarePlanShowActionsTest extends TestCase
{
    use BuildsDeviceRequestResponses;
    use BuildsServiceRequestResponses;
    use CreatesFhirCarePlans;

    use BuildsMedicationRequestResponses;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected Person $person;

    protected User $user;

    protected Employee $employee;

    protected LegalEntity $legalEntity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockBasicDictionaries([
            'SERVICE_REQUEST_PRIORITY' => ['routine' => 'Планове', 'urgent' => 'Ургентне'],
            'device_request_priority' => ['routine' => 'Плановий', 'urgent' => 'Ургентний', 'forced' => 'Примусовий'],
        ]);

        config(['cipher.api.domain' => 'https://cipher.invalid']);
        Cache::put('knedp_certificate_authority', [], 60);

        $this->person = Person::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Action',
            'last_name' => 'Patient',
            'birth_date' => '1991-02-02',
            'gender' => 'MALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $this->legalEntity);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Action',
            'last_name' => 'Doctor',
            'tax_id' => '1122334455',
            'birth_date' => '1975-01-01',
            'gender' => 'MALE',
        ]);

        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'action_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Dr Action',
            'employee_type' => Role::DOCTOR->value,
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $this->legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $this->user->id,
            'party_id' => $party->id,
        ]);

        $this->user->employees()->attach($this->employee->id);

        if (config('permission.teams')) {
            setPermissionsTeamId($this->legalEntity->id);
        }

        $this->grantMedicalEventAbilities($this->user);
    }

    public function test_plan_detail_sync_keeps_patient_and_approval_context_in_its_job_payload(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');
        Bus::fake();

        Livewire::test(CarePlanShow::class, ['carePlan' => $plan])->call('sync')->assertHasNoErrors();

        Bus::assertBatched(function (PendingBatch $batch) use ($plan): bool {
            $job = $batch->jobs->first();
            $this->assertSame($plan->uuid, $job->resourceUuid);
            $this->assertSame([
                'patient_uuid' => $this->person->uuid,
                'person_id' => $this->person->id,
                'patient_care_plan_registry' => true,
                'care_plan_approvals' => true,
            ], $job->patientContext);

            return true;
        });
    }

    public function test_approved_plan_loads_report_identifier_codes_and_preserves_patient_isolation(): void
    {
        $this->actingAs($this->user);
        $carePlan = $this->makeSignedNewPlan();
        $this->grantApproval($carePlan, $this->employee, ApprovalStatus::ACTIVE->value);
        $author = Identifier::create(['value' => $this->employee->uuid]);
        $displayCode = Identifier::create(['value' => 'TEST-DISPLAY', 'display_value' => 'Тестовий діагностичний звіт']);
        $fallbackCode = Identifier::create(['value' => 'TEST-FALLBACK']);
        $otherPerson = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE']);
        $reports = collect([
            [$this->person->id, $displayCode->id],
            [$this->person->id, $fallbackCode->id],
            [$otherPerson->id, $displayCode->id],
        ])->map(fn (array $fixture) => DiagnosticReport::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $fixture[0], 'code_id' => $fixture[1],
            'status' => 'final', 'issued' => '2026-10-23 09:00:00',
            'recorded_by_id' => $author->id, 'primary_source' => true,
        ]));
        $api = Mockery::mock(CarePlanApi::class);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getData', 'validate')->andReturn([]);
        $api->shouldReceive('getDetails')->andReturn($response);
        $this->app->instance(CarePlanApi::class, $api);
        $wasPreventingMissingAttributes = Model::preventsAccessingMissingAttributes();
        $wasPreventingLazyLoading = Model::preventsLazyLoading();
        Model::preventAccessingMissingAttributes();
        Model::preventLazyLoading();

        try {
            Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan->fresh()])->assertSuccessful();
            $choices = Livewire::test(CarePlanServiceActivity::class, ['carePlanId' => $carePlan->id])
                ->instance()->reasons[ResourceType::DIAGNOSTIC_REPORT->value];

            $this->assertCount(2, $choices);
            $this->assertSame('Тестовий діагностичний звіт', $choices[$reports[0]->uuid]->name);
            $this->assertSame('TEST-FALLBACK', $choices[$reports[1]->uuid]->name);
            $this->assertSame('23.10.2026', $choices[$reports[0]->uuid]->date);
            $this->assertArrayNotHasKey($reports[2]->uuid, $choices);
            $this->assertTrue($this->user->can('cancel', $carePlan));
        } finally {
            Model::preventAccessingMissingAttributes($wasPreventingMissingAttributes);
            Model::preventLazyLoading($wasPreventingLazyLoading);
        }
    }

    public function test_new_plan_without_approval_shows_activate_and_hides_lifecycle_buttons(): void
    {
        $this->actingAs($this->user);

        $carePlan = $this->makeSignedNewPlan();

        $component = Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan]);

        $this->assertTrue($component->instance()->canRequestPatientApproval);
        $this->assertFalse($this->user->can('cancel', $carePlan));
        $component
            ->assertSee(__('care-plan.activate_plan_patient_approval'))
            ->assertDontSeeHtml("\$dispatch('cancel-care-plan')")
            ->assertDontSeeHtml("\$dispatch('complete-care-plan')");
    }

    public function test_referral_sync_checks_ownership_for_the_requested_resource_kind(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $uuid = (string) Str::uuid();
        ServiceRequestRequest::create([
            'uuid' => $uuid, 'employee_id' => $this->employee->id,
            'person_id' => $this->person->id, 'status' => 'new', 'service_id' => '37003-00',
        ]);
        $otherPerson = Person::create([
            'uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE',
            'patient_signed' => true, 'process_disclosure_data_consent' => true,
        ]);
        $device = DeviceRequestRequest::create([
            'uuid' => $uuid, 'employee_id' => $this->employee->id,
            'person_id' => $otherPerson->id, 'status' => 'new', 'device_id' => (string) Str::uuid(),
        ]);
        $this->mock(DeviceRequestApi::class)->shouldNotReceive('getById');

        Livewire::test(DeviceRequestRequestSubmission::class, ['personId' => $plan->personId])
            ->call('sync', $uuid)
            ->assertSee(__('referrals.messages.action_unavailable'))
            ->assertNotDispatched('flashMessage');
        $this->assertSame('new', $device->fresh()->status);
        $this->assertSame($otherPerson->id, $device->fresh()->personId);
    }

    public function test_device_request_is_updated_from_ehealth_and_starts_its_activity(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $this->grantCarePlanWriteApproval($plan, $this->employee);
        $activity = $this->createFhirCarePlanActivity([
            'uuid' => (string) Str::uuid(), 'care_plan_id' => $plan->id, 'author_id' => $this->employee->id,
            'status' => 'scheduled', 'kind' => 'device_request', 'product_reference' => (string) Str::uuid(),
        ]);
        $device = DeviceRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'employee_id' => $this->employee->id, 'person_id' => $this->person->id,
            'status' => 'new', 'device_id' => (string) Str::uuid(), 'quantity' => 1,
            'based_on_id' => Identifier::create(['value' => $activity->uuid])->id,
        ]);
        $response = $this->deviceRequestResponse([
            'id' => $device->uuid, 'requisition' => '0000-AAAA-BBBB-CCCC',
            'subject' => $this->deviceReference('patient', $this->person->uuid),
            'requester' => $this->deviceReference('employee', $this->employee->uuid),
            'based_on' => [
                $this->deviceReference('care_plan', $plan->uuid),
                $this->deviceReference('activity', $activity->uuid),
            ],
        ]);
        $this->mock(DeviceRequestApi::class)->shouldReceive('getById')->once()
            ->with($this->person->uuid, $device->uuid)->andReturn($response);

        Livewire::test(DeviceRequestRequestSubmission::class, ['personId' => $plan->personId])
            ->call('sync', $device->uuid)
            ->assertDispatched('device-request-updated')
            ->assertSee(DeviceRequestStatus::ACTIVE->label());

        $this->assertSame('active', $device->fresh()->status);
        $this->assertSame('0000-AAAA-BBBB-CCCC', $device->fresh()->requestNumber);
        $this->assertSame(CarePlanActivity::STATUS_IN_PROGRESS, $activity->fresh()->status);
    }

    public function test_empty_new_plan_with_approval_offers_cancel_but_not_complete(): void
    {
        $this->actingAs($this->user);

        $carePlan = $this->makeSignedNewPlan();
        $this->grantApproval($carePlan, $this->employee, ApprovalStatus::ACTIVE->value);

        $component = Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan->fresh()]);

        $this->assertFalse($component->instance()->canRequestPatientApproval);
        $this->assertTrue($this->user->can('cancel', $carePlan));
        $component
            ->assertDontSeeHtml('$dispatch(\'request-care-plan-approval\')')
            ->assertSeeHtml("\$dispatch('cancel-care-plan')")
            ->assertDontSeeHtml("\$dispatch('complete-care-plan')");
    }

    public function test_cancelled_plan_hides_lifecycle_buttons_and_blocks_cancel(): void
    {
        $this->actingAs($this->user);

        $carePlan = $this->makeSignedNewPlan();
        $carePlan->update(['status' => 'cancelled']);
        $this->grantApproval($carePlan, $this->employee, ApprovalStatus::ACTIVE->value);

        $component = Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan->fresh()]);

        $this->assertTrue($component->instance()->isTerminalCarePlan);
        $this->assertFalse($this->user->can('cancel', $carePlan));
        $this->assertFalse($component->instance()->canRequestPatientApproval);
        $component
            ->assertDontSeeHtml("\$dispatch('cancel-care-plan')")
            ->assertDontSeeHtml("\$dispatch('complete-care-plan')")
            ->assertDontSeeHtml('$dispatch(\'request-care-plan-approval\')')
            ->assertSee(__('care-plan.status.cancelled'))
            ->assertSee(__('forms.synchronise_with_eHealth'));
    }

    public function test_show_page_offers_ehealth_sync_next_to_new_activity_actions(): void
    {
        $this->actingAs($this->user);
        $carePlan = $this->makeSignedNewPlan();
        $this->grantCarePlanWriteApproval($carePlan, $this->employee);

        Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan])
            ->assertSee(__('forms.synchronise_with_eHealth'))
            ->assertSee(__('care-plan.new_prescription'));
    }

    public function test_page_is_closed_once_the_user_loses_the_access(): void
    {
        $this->withoutVite();
        $this->actingAs($this->user);
        $component = Livewire::test(CarePlanShow::class, ['carePlan' => $this->makeSignedNewPlan()])->assertOk();

        $this->user->syncPermissions([]);
        $this->user->syncRoles([]);

        $component->call('checkPlanSubmissionStatus')->assertNotFound();
    }

    public function test_page_asks_the_approvals_to_request_the_access(): void
    {
        $this->actingAs($this->user);

        Livewire::test(CarePlanShow::class, ['carePlan' => $this->makeSignedNewPlan()])
            ->assertSeeHtml('$dispatch(\'request-care-plan-approval\')')
            ->assertSet('showActivationPrompt', true)
            ->call('acceptPlanActivation')
            ->assertSet('showActivationPrompt', false)
            ->assertDispatched('request-care-plan-approval');
    }

    public function test_activity_page_loads_multiple_prescriptions_with_strict_identifier_relations(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $activity = $this->createFhirCarePlanActivity([
            'care_plan_id' => $plan->id, 'author_id' => $this->employee->id,
            'uuid' => (string) Str::uuid(), 'kind' => 'medication_request', 'status' => 'draft',
        ]);
        foreach (range(1, 2) as $index) {
            $basis = Identifier::create(['value' => $activity->uuid]);
            MedicationRequestRequest::create([
                'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id,
                'employee_id' => $this->employee->id, 'based_on_id' => $basis->id,
                'status' => 'signed', 'request_number' => 'SYNTHETIC-'.$index,
            ]);
        }
        $previous = Model::preventsLazyLoading();
        Model::preventLazyLoading();

        try {
            Livewire::test(CarePlanActivityShow::class, ['carePlan' => $plan, 'activity' => $activity])->assertOk()
                ->assertSet('prescriptions', static fn (array $rows): bool => count($rows) === 2);
        } finally {
            Model::preventLazyLoading($previous);
        }
    }

    public function test_existing_patient_approval_reuses_representative_sms_confirmation(): void
    {
        $this->actingAs($this->user);
        $role = RoleModel::findOrCreate('DOCTOR', 'web');
        $role->givePermissionTo(Permission::findOrCreate('approval:create', 'web'));
        $this->user->assignRole($role);
        $this->user->givePermissionToParent(...$role->permissions);
        $service = $this->mock(PatientApprovalService::class)->makePartial();
        $service->shouldReceive('details')->once()->with(Mockery::type(Person::class), 'approval')
            ->andReturn(['authentication_method_current' => ['type' => 'THIRD_PERSON', 'number' => '+38093*****85']]);
        $service->shouldReceive('smsResendAvailableAt')->once()->andReturn(now()->addMinute()->timestamp);
        $this->mock(PersonApi::class)->shouldNotReceive('getAuthMethods');
        $component = new PatientApproval();
        $component->personId = $this->person->id;
        $component->step = 'confirming';
        $component->approvalId = 'approval';
        $component->selectedAuthType = 'THIRD_PERSON';
        $component->selectedAuthUuid = (string) Str::uuid();

        $component->continueAfterCreation();

        $this->assertSame('code', $component->step);
        $this->assertSame('+38093*****85', $component->smsPhone);
    }

    private function makeSignedNewPlan(): CarePlan
    {
        return $this->createFhirCarePlan([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->legalEntity->id,
            'period_start' => now()->format('Y-m-d'),
            'title' => 'Show Actions Plan',
            'status' => 'new',
        ]);
    }

    public function test_synced_plan_with_code_only_category_renders_under_strict_eloquent_guards(): void
    {
        $this->actingAs($this->user);
        $this->withoutExceptionHandling();
        $this->assertTrue($this->user->can('care_plan:read'));
        $plan = $this->makeSignedNewPlan();
        $plan->categoryConcept()->update(['text' => null]);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('getData', 'validate')->andReturn([]);
        $this->mock(CarePlanApi::class)
            ->shouldReceive('getDetails')->andReturn($response);
        $previous = Model::preventsAccessingMissingAttributes();
        Model::preventAccessingMissingAttributes();

        try {
            Livewire::test(CarePlanShow::class, ['carePlan' => $plan->fresh()])
                ->assertOk()->assertSee('Show Actions Plan')->assertSee('TEST');
        } finally {
            Model::preventAccessingMissingAttributes($previous);
        }
    }

    public function test_supporting_episode_display_is_patient_scoped_and_does_not_change_fhir_references(): void
    {
        $episode = Episode::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id,
            'name' => 'Контроль лікування', 'status' => 'active',
        ]);
        $episode->period()->create(['start' => '2026-10-26']);
        $plan = $this->createFhirCarePlan([
            'person_id' => $this->person->id, 'legal_entity_id' => $this->legalEntity->id,
            'author_id' => $this->employee->id,
            'supporting_info' => ['episodes' => [['uuid' => $episode->uuid]]],
        ]);
        $before = $this->storedCarePlanResource($plan->id)['supportingInfo'];
        $this->actingAs($this->user);

        $component = Livewire::test(CarePlanShow::class, ['carePlan' => $plan])->assertSee('Контроль лікування');
        $this->assertSame([['date' => '26.10.2026', 'name' => 'Контроль лікування']], $component->instance()->episodes);
        $this->assertSame($before, $this->storedCarePlanResource($plan->id)['supportingInfo']);

        $episode->update(['person_id' => Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE'])->id]);
        $this->assertSame(
            [['date' => '-', 'name' => __('care-plan.reference_unavailable')]],
            Livewire::test(CarePlanShow::class, ['carePlan' => $plan])->instance()->episodes,
        );
    }

    public function test_plan_details_render_local_references_and_status_reason_without_a_remote_read(): void
    {
        $this->actingAs($this->user);
        $this->mock(CarePlanApi::class)->shouldNotReceive('getDetails');
        $plan = $this->createFhirCarePlan([
            'person_id' => $this->person->id, 'legal_entity_id' => $this->legalEntity->id, 'author_id' => $this->employee->id,
            'title' => '<script>unsafe</script>', 'supporting_info' => ['episodes' => [['uuid' => (string) Str::uuid()]]],
        ]);
        $reason = CodeableConcept::create(['text' => 'Confirmed reason']);
        $reason->coding()->create(['system' => 'eHealth/care_plan_cancel_reasons', 'code' => 'synthetic_reason']);
        $plan->statusReasonConcept()->associate($reason);
        $plan->fill(['status' => 'cancelled', 'requisition' => 'PLAN-1234'])->save();

        $component = Livewire::test(CarePlanShow::class, ['carePlan' => $plan])
            ->assertSee('PLAN-1234')->assertSee('Confirmed reason')
            ->assertSeeHtml('&lt;script&gt;unsafe')->assertDontSeeHtml('<script>unsafe');

        $this->assertSame([__('care-plan.reference_unavailable')], $component->instance()->remoteDetails['supporting_info']);

        $plan->supportingInfoReferences()->first()->update(['display_value' => 'Епізод з ЕСОЗ']);
        $this->assertSame(
            ['Епізод з ЕСОЗ'],
            Livewire::test(CarePlanShow::class, ['carePlan' => $plan])->instance()->remoteDetails['supporting_info'],
        );
    }

    public function test_queued_plan_offers_the_access_only_after_confirmed_creation(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $plan->update(['status' => 'draft']);
        $link = $plan->ehealthLinks()->create(['entity' => 'job', 'status' => 'PENDING']);
        $planResponse = new EHealthResponse(new Response(200, [], '{"data":[]}'));
        $this->mock(CarePlanApi::class)->shouldReceive('getDetails')->andReturn($planResponse);

        $component = Livewire::withQueryParams(['activate' => 1])->test(CarePlanShow::class, ['carePlan' => $plan])
            ->assertSet('activateAfterSubmission', true)->assertSet('showActivationPrompt', false);
        $plan->update(['status' => 'new']);
        $link->update(['status' => 'PROCESSED']);
        $component->call('checkPlanSubmissionStatus')->assertSet('showActivationPrompt', true)
            ->assertNotDispatched('request-care-plan-approval')
            ->call('acceptPlanActivation')->assertSet('showActivationPrompt', false)
            ->assertDispatched('request-care-plan-approval')
            ->assertSet('activateAfterSubmission', false)
            ->call('checkPlanSubmissionStatus')->assertSet('showActivationPrompt', false);
    }

    public function test_activity_receipt_tracks_pending_and_confirmed_referral_number(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $activity = $this->createFhirCarePlanActivity(['care_plan_id' => $plan->id, 'author_id' => $this->employee->id]);
        $basedOn = Identifier::create(['value' => $activity->uuid]);
        $referral = ServiceRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'employee_id' => $this->employee->id,
            'based_on_id' => $basedOn->id, 'status' => 'draft', 'service_id' => (string) Str::uuid(),
        ]);
        $link = $referral->ehealthLinks()->create(['entity' => 'job', 'status' => 'PENDING']);
        $component = Livewire::test(CarePlanActivityShow::class, ['carePlan' => $plan, 'activity' => $activity])
            ->assertOk()->assertSet("submissionStates.$referral->uuid.status", 'PENDING')->assertSee('Очікується')->assertSeeHtml('wire:poll.3s="checkSubmissionStatus"');
        $referral->update(['status' => 'active', 'request_number' => 'SYNTHETIC-REFERRAL']);
        $link->update(['status' => 'PROCESSED']);
        $component->call('checkSubmissionStatus')
            ->assertSet("submissionStates.$referral->uuid.status", 'PROCESSED')
            ->assertSet("submissionStates.$referral->uuid.number", 'SYNTHETIC-REFERRAL');
    }

    public function test_activity_page_names_the_stored_grounds_and_shows_the_local_dates_and_outcomes(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $concept = CodeableConcept::create(['text' => 'Назва діагнозу']);
        $concept->coding()->create(['system' => 'eHealth/ICD10_AM/condition_codes', 'code' => 'SYNTHETIC']);
        $conditionUuid = (string) Str::uuid();
        $missingUuid = (string) Str::uuid();
        Condition::create([
            'uuid' => $conditionUuid, 'person_id' => $this->person->id, 'primary_source' => true,
            'clinical_status' => 'active', 'verification_status' => 'confirmed', 'code_id' => $concept->id,
            'context_id' => Identifier::create(['value' => (string) Str::uuid()])->id, 'onset_date' => now(),
        ]);
        $activity = $this->createFhirCarePlanActivity([
            'care_plan_id' => $plan->id, 'author_id' => $this->employee->id,
            'scheduled_period_start' => '2026-11-10', 'scheduled_period_end' => '2026-11-20',
            'reason_reference' => ["Condition/$conditionUuid", "Condition/$missingUuid", "Observation/$conditionUuid"],
        ]);
        $outcome = CodeableConcept::create(['text' => null]);
        $outcome->coding()->create(['system' => 'eHealth/care_plan_activity_outcomes', 'code' => 'synthetic_outcome']);
        $activity->outcomeConcepts()->attach($outcome->id, ['position' => 0]);

        $component = Livewire::test(CarePlanActivityShow::class, ['carePlan' => $plan, 'activity' => $activity])
            ->assertOk()
            ->assertSee('10.11.2026')->assertSee('20.11.2026')->assertSee('synthetic_outcome');

        $this->assertSame(
            ['Назва діагнозу', "condition/$missingUuid", "observation/$conditionUuid"],
            $component->instance()->reasonLabels,
        );
    }

    public function test_activity_displays_service_name_from_cached_nested_catalog_without_an_api_lookup(): void
    {
        $this->actingAs($this->user);
        Http::preventStrayRequests();
        $plan = $this->makeSignedNewPlan();
        $serviceUuid = (string) Str::uuid();
        $activity = $this->createFhirCarePlanActivity([
            'care_plan_id' => $plan->id, 'author_id' => $this->employee->id, 'product_reference' => $serviceUuid,
        ]);
        Cache::put('dictionaries.service', [[
            'id' => (string) Str::uuid(), 'groups' => [[
                'id' => (string) Str::uuid(), 'services' => [[
                    'id' => $serviceUuid, 'code' => 'SYNTHETIC', 'name' => 'Українська назва послуги', 'category' => 'diagnostic_procedure',
                ]],
            ]],
        ]], now()->addDay());
        Cache::put('dictionaries.service:fresh', true, now()->addDay());

        Livewire::test(CarePlanActivityShow::class, ['carePlan' => $plan, 'activity' => $activity])
            ->assertOk()->assertSet('productLabel', 'SYNTHETIC Українська назва послуги');
    }

    public function test_legacy_new_plan_opens_for_sync_without_enabling_mutations(): void
    {
        $this->actingAs($this->user);
        $plan = CarePlan::forceCreate([
            'personId' => $this->person->id, 'legalEntityId' => $this->legalEntity->id,
            'uuid' => (string) Str::uuid(), 'title' => 'Historical new plan', 'status' => 'new',
        ]);
        Livewire::test(CarePlanShow::class, ['carePlan' => $plan])
            ->assertOk()->assertSee('Historical new plan')
            ->assertSee(__('forms.synchronise_with_eHealth'))
            ->assertSee(__('care-plan.full_sync_required'))
            ->assertDontSeeHtml('wire:click="initActivityForm')
            ->assertDontSeeHtml("\$dispatch('cancel-care-plan')")
            ->assertDontSeeHtml("\$dispatch('complete-care-plan')");
    }

    public function test_service_catalog_filters_categories_and_resets_for_another_selection(): void
    {
        config(['pagination.per_page' => '']);
        $this->actingAs($this->user);
        $groupId = (string) Str::uuid();
        $laboratoryId = (string) Str::uuid();
        $this->cacheServicePickerCatalog($groupId, $laboratoryId);

        Livewire::test(ServiceCatalog::class, [
            'legalEntity' => $this->legalEntity, 'selectionMode' => true,
            'allowGroupSelection' => true, 'selectionEvent' => 'care-plan-service-selected',
        ])->set('filterCategory', 'laboratory_procedure')->call('search')
            ->assertSee('Аналіз; вітамін B12')->assertDontSee('Реабілітаційна послуга')
            ->call('resetFilters')->assertSee('Аналіз; вітамін B12')->assertSee('Реабілітаційна послуга')
            ->call('selectService', $groupId)->assertDispatched('care-plan-service-selected', function ($event, $parameters) use ($groupId): bool {
                return $parameters['service']['id'] === $groupId && $parameters['service']['type'] === 'service_group';
            });
    }

    private function cacheServicePickerCatalog(string $groupId, string $laboratoryId, bool $requestAllowed = true): void
    {
        $this->mockBasicDictionaries(['SERVICE_CATEGORY' => [
            'laboratory_procedure' => 'Лабораторні процедури', 'procedure' => 'Процедури',
        ], 'eHealth/SNOMED/service_request_categories' => [
            'laboratory_procedure' => 'Лабораторні дослідження', 'procedure' => 'Процедури',
        ], 'SERVICE_REQUEST_PRIORITY' => ['routine' => 'Планове', 'urgent' => 'Ургентне']]);
        Cache::put('dictionaries.service', [[
            'id' => $groupId, 'code' => 'GROUP', 'name' => 'Група послуг',
            'is_active' => true, 'request_allowed' => $requestAllowed,
            'services' => [
                ['id' => $laboratoryId, 'code' => 'B34015', 'name' => 'Аналіз; вітамін B12',
                    'category' => 'laboratory_procedure', 'is_active' => true, 'request_allowed' => true],
                ['id' => (string) Str::uuid(), 'code' => 'REHAB', 'name' => 'Реабілітаційна послуга',
                    'category' => 'procedure', 'is_active' => true, 'request_allowed' => true],
            ],
        ]], now()->addDay());
        Cache::put('dictionaries.service:fresh', true, now()->addDay());
        Cache::put(MedicalProgramDictionary::KEY, [], now()->addDay());
        Cache::put(MedicalProgramDictionary::KEY . ':fresh', true, now()->addDay());
    }

    #[DataProvider('referralPages')]
    public function test_referral_pages_show_the_care_plan_service_request_drawer(string $page): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $this->grantCarePlanWriteApproval($plan, $this->employee);
        $activity = $this->createFhirCarePlanActivity([
            'care_plan_id' => $plan->id, 'author_id' => $this->employee->id,
            'kind' => 'service_request', 'status' => 'scheduled',
            'product_reference' => (string) Str::uuid(), 'quantity' => 3,
        ]);
        $parameters = ['carePlan' => $plan];
        if ($page !== CarePlanShow::class) {
            $parameters['activity'] = $activity;
        }

        Livewire::test($page, $parameters)
            ->assertSeeLivewire(CarePlanServiceRequestRequest::class)
            ->assertSeeLivewire(ServiceRequestRequestSubmission::class);
    }

    public static function referralPages(): array
    {
        return [
            'plan' => [CarePlanShow::class],
            'activity' => [CarePlanActivityShow::class],
        ];
    }

    public function test_referral_drawer_is_not_shown_without_current_patient_access(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();

        Livewire::test(CarePlanShow::class, ['carePlan' => $plan])
            ->assertDontSeeLivewire(CarePlanServiceRequestRequest::class);
    }

    public function test_group_no_longer_allowed_for_requests_cannot_be_referred(): void
    {
        $this->actingAs($this->user);
        $groupId = (string) Str::uuid();
        $laboratoryId = (string) Str::uuid();
        $this->cacheServicePickerCatalog($groupId, $laboratoryId);
        $plan = $this->makeSignedNewPlan();
        $this->grantCarePlanWriteApproval($plan, $this->employee);
        Livewire::test(CarePlanServiceActivity::class, ['carePlanId' => $plan->id])
            ->dispatch('create-care-plan-service-activity')
            ->dispatch('care-plan-service-selected', service: ['id' => $groupId])
            ->call('save')
            ->assertHasNoErrors();
        $activity = CarePlanActivity::whereCarePlanId($plan->id)->firstOrFail();
        $activity->update(['status' => 'scheduled']);
        $this->cacheServicePickerCatalog($groupId, $laboratoryId, requestAllowed: false);
        $this->app->forgetInstance(DictionaryManager::class);
        Livewire::test(CarePlanServiceRequestRequest::class, ['carePlanId' => $plan->id])
            ->call('open', $activity->id)
            ->assertSet('showDrawer', false)
            ->assertSee(__('care-plan.service_group_referral_not_allowed'));
    }

    private function grantApproval(CarePlan $carePlan, Employee $employee, string $status): void
    {
        $identifier = Identifier::create(['value' => $employee->uuid]);

        Approval::create([
            'uuid' => (string) Str::uuid(),
            'approvable_type' => CarePlan::class,
            'approvable_id' => $carePlan->id,
            'granted_to_id' => $identifier->id,
            'granted_to_type' => 'employee',
            'status' => $status,
            'is_verified' => true,
            'access_level' => 'write',
            'expires_at' => now()->addYear(),
        ]);
    }

    public static function cancellationDenials(): array
    {
        return [
            'creator without scope' => [false, true],
            'scope without authorship, receipt or declaration' => [true, false],
        ];
    }

    #[DataProvider('cancellationDenials')]
    public function test_cancellation_denial_blocks_cancel_and_recreate_without_side_effects(bool $hasScope, bool $isCreator): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $this->grantApproval($plan, $this->employee, ApprovalStatus::ACTIVE->value);
        $approval = $plan->approvals()->firstOrFail();
        if ($isCreator) {
            $approval->update(['created_by_id' => $approval->grantedToId]);
        } else {
            $stranger = Identifier::create(['value' => (string) Str::uuid()]);
            $approval->update(['granted_to_id' => $stranger->id]);
        }
        if ($hasScope) {
            $this->grantMedicalEventAbilities($this->user, ['approval:cancel']);
        }
        $this->mock(PersonApi::class)->shouldNotReceive('getAuthMethods');
        $this->mock(ApprovalApi::class)->shouldNotReceive('cancelApproval', 'createApproval', 'verify');

        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $this->legalEntity, 'carePlan' => $plan])
            ->call('cancelApproval', $approval->uuid)->assertSee(__('approval.messages.cancel_forbidden'))
            ->call('recreateApproval', $approval->uuid)->assertSee(__('approval.messages.cancel_forbidden'));

        $this->assertSame(ApprovalStatus::ACTIVE->value, $approval->fresh()->status);
        $this->assertSame(1, $plan->approvals()->count());
    }

    public function test_terminal_plan_can_revoke_an_existing_approval_but_cannot_grant_a_new_one(): void
    {
        $this->actingAs($this->user);
        $plan = $this->makeSignedNewPlan();
        $plan->update(['status' => 'completed']);
        $this->grantApproval($plan, $this->employee, ApprovalStatus::ACTIVE->value);
        $approval = $plan->approvals()->firstOrFail();
        $approval->update(['created_by_id' => $approval->grantedToId]);
        $approvalUuid = $approval->uuid;
        $this->grantMedicalEventAbilities($this->user, ['approval:cancel']);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->andReturn(['id' => $approvalUuid]);
        $response->shouldReceive('getStatusCode')->andReturn(201);
        $this->mock(PersonApi::class)->shouldNotReceive('getAuthMethods');
        $this->mock(ApprovalApi::class)->shouldReceive('cancelApproval')->once()
            ->with($this->person->uuid, $approvalUuid)->andReturn($response);
        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $this->legalEntity, 'carePlan' => $plan->fresh()])
            ->assertSet('isReadOnly', true)->assertSeeHtml('wire:click="cancelApproval')
            ->call('cancelApproval', $approvalUuid)->assertSee(__('care-plan.approval_cancelled'))
            ->call('cancelApproval', (string) Str::uuid())->assertSee(__('approval.messages.cancel_forbidden'));
        $plan->approvals()->whereUuid($approvalUuid)->update(['status' => ApprovalStatus::PENDING->value, 'is_verified' => false, 'expires_at' => null]);
        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $this->legalEntity, 'carePlan' => $plan->fresh()])
            ->assertSeeHtml('wire:click="cancelApproval')
            ->assertDontSee(__('care-plan.no_approvals_found'))
            ->assertDontSeeHtml('wire:click="recreateApproval')
            ->assertDontSeeHtml('wire:click="resumeApproval')
            ->call('createApproval')->assertSee(__('care-plan.cannot_grant_terminal', ['status' => CarePlanStatus::labelFor($plan->status)]));
    }
}
