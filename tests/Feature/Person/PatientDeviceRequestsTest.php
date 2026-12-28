<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Classes\eHealth\Api\DeviceDefinition;
use App\Classes\eHealth\Api\Patient\DeviceRequest;
use App\Classes\eHealth\Middleware\CheckSessionToken;
use App\Contracts\SignatureProvider;
use App\Http\Middleware\EnsureSingleSession;
use App\Livewire\DeviceRequest\DeviceRequestIndex;
use App\Livewire\Person\Records\PatientDeviceRequests;
use App\Livewire\Person\Records\PatientDeviceRequestView;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\Relations\Party;
use App\Models\User;
use App\Repositories\LegalEntityRepository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class PatientDeviceRequestsTest extends TestCase
{
    use BuildsDeviceRequestResponses;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    private LegalEntity $legalEntity;
    private Person $person;
    private User $user;
    private Employee $employee;
    private string $requestId;
    private string $programId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['pagination.per_page' => 10]);
        app()->setLocale('uk');
        $this->requestId = (string) Str::uuid();
        $this->programId = (string) Str::uuid();
        $this->mockBasicDictionaries([
            'eHealth/assistive_devices' => ['orthosis' => 'Ортез'],
            'device_definition_classification_type' => [],
            'device_request_code_parameter' => ['brakes' => 'Здатність відкриватися'],
            'device_definition_packaging_type' => ['box' => 'Коробка'],
            'device_unit' => ['piece' => 'Штука'],
            'FUNDING_SOURCE' => [],
        ]);
        Cache::put(MedicalProgramDictionary::KEY, [['id' => $this->programId, 'name' => 'Доступні вироби', 'type' => 'DEVICE', 'is_active' => true, 'medical_program_settings' => []]], now()->addDay());
        Cache::put(MedicalProgramDictionary::KEY.':fresh', true, now()->addDay());
        $party = Party::forceCreate(['uuid' => (string) Str::uuid(), 'firstName' => 'Олена', 'lastName' => 'Лікар',
            'taxId' => '1122334455', 'birthDate' => '1980-02-02', 'gender' => 'FEMALE']);
        $this->user = User::forceCreate(['uuid' => (string) Str::uuid(), 'email' => Str::uuid().'@example.com', 'password' => 'test', 'partyId' => $party->id]);
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);
        $this->legalEntity = LegalEntity::forceCreate(['uuid' => (string) Str::uuid(), 'status' => 'ACTIVE',
            'syncStatus' => 'COMPLETED', 'legalEntityTypeId' => $typeId, 'isActive' => true]);
        $this->instance('legalEntity', $this->legalEntity);
        setPermissionsTeamId($this->legalEntity->id);
        $this->employee = Employee::forceCreate(['uuid' => (string) Str::uuid(), 'userId' => $this->user->id,
            'partyId' => $party->id, 'legalEntityId' => $this->legalEntity->id, 'employeeType' => 'DOCTOR',
            'status' => 'APPROVED', 'isActive' => true, 'position' => 'Doctor', 'startDate' => now()->toDateString()]);
        $this->user->employees()->attach($this->employee->id);
        $this->person = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $this->person->names()->forceCreate(['firstName' => 'Тарас', 'lastName' => 'Шевченко', 'language' => 'uk']);
        $this->actingAs($this->user);
        $this->grantMedicalEventAbilities($this->user);
        $signature = Mockery::mock(SignatureProvider::class);
        $signature->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $this->instance(SignatureProvider::class, $signature);
    }

    private function grantPatientReadAccess(array $attributes = []): Approval
    {
        return Approval::create(array_replace([
            'uuid' => (string) Str::uuid(), 'approvable_type' => Person::class, 'approvable_id' => $this->person->id,
            'granted_to_id' => Identifier::create(['value' => $this->employee->uuid])->id, 'granted_to_type' => 'employee',
            'status' => 'active', 'is_verified' => true, 'expires_at' => now()->addHour(), 'access_level' => 'read',
        ], $attributes));
    }

    private function record(): array
    {
        return ['id' => $this->requestId, 'status' => 'active', 'intent' => 'order', 'requisition' => '0000-KQR5-ADR4-N5F1',
            'code' => ['coding' => [['code' => 'orthosis', 'system' => 'eHealth/assistive_devices']]],
            'authored_on' => '2026-10-28', 'dispense_valid_to' => '2026-11-28',
            'quantity' => ['value' => 1, 'system' => 'device_unit', 'code' => 'piece'],
            'program' => $this->deviceReference('medical_program', $this->programId),
            'subject' => $this->deviceReference('patient', $this->person->uuid),
            'requester_legal_entity' => ['display_value' => 'Лікарня №4', ...$this->deviceReference('legal_entity', $this->legalEntity->uuid)],
            'encounter' => $this->deviceReference('encounter', (string) Str::uuid()),
            'parameter' => [['code' => ['coding' => [['system' => 'device_request_code_parameter', 'code' => 'brakes']]], 'value_boolean' => false]],
            'reason' => [['display_value' => '<script>reason</script>', ...$this->deviceReference('condition', (string) Str::uuid())]]];
    }

    public function test_registry_uses_patient_scoped_search_and_links_to_the_new_detail_page(): void
    {
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])->andReturn($this->deviceRequestResponse([$this->record()]));
        $this->instance(DeviceRequest::class, $api);
        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSee('Ортез')->assertSee('Лікарня №4')->assertSee('28.10.2026')
            ->assertSeeHtml(route('persons.device-requests.view', [$this->legalEntity, 'person' => $this->person, 'deviceRequest' => $this->requestId]));
    }

    public function testRequesterFilterChangesClearingResetAndPaginationPreservePatientApiContext(): void
    {
        $this->grantPatientReadAccess();
        $otherEntityUuid = (string) Str::uuid();
        $episodeUuid = (string) Str::uuid();
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, ['page' => 1])
            ->andReturn($this->deviceRequestResponse([], 3));
        $filters = ['requester_legal_entity' => $otherEntityUuid, 'status' => 'active', 'context_episode_id' => $episodeUuid];
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, $filters + ['page' => 1])->andReturn($this->deviceRequestResponse([], 3));
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, $filters + ['page' => 2])->andReturn($this->deviceRequestResponse([], 3));
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, ['status' => 'active', 'context_episode_id' => $episodeUuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([], 3));
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, ['requester_legal_entity' => $otherEntityUuid, 'status' => 'active', 'context_episode_id' => $episodeUuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([], 3));
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, ['page' => 1])->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceRequest::class, $api);

        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSet('filters.parameters.requester_legal_entity', '')
            ->set('filters.parameters.requester_legal_entity', $otherEntityUuid)
            ->set('filters.parameters.status', 'active')->set('filters.parameters.context_episode_id', $episodeUuid)
            ->call('search')->assertHasNoErrors()->assertSet('filters.requesterEntitySearch', $otherEntityUuid)
            ->call('goToPage', 2)->assertSet('page', 2)->assertSet('filters.parameters.requester_legal_entity', $otherEntityUuid)
            ->set('filters.parameters.requester_legal_entity', '')->call('search')->assertSet('filters.requesterEntitySearch', '')
            ->set('filters.parameters.requester_legal_entity', $otherEntityUuid)->call('search')
            ->call('resetFilters')->assertSet('filters.requesterEntitySearch', '')->assertSet('page', 1)
            ->assertSet('personId', $this->person->id)->assertHasNoErrors();
    }

    public function testInvalidRequesterUuidShowsAFieldErrorWithoutCallingApi(): void
    {
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()
            ->with($this->person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceRequest::class, $api);
        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->set('filters.parameters.requester_legal_entity', 'not-a-uuid')->call('search')
            ->assertHasErrors(['filters.parameters.requester_legal_entity' => 'uuid']);
    }

    public function test_search_without_patient_approval_stays_in_the_current_entity_after_clearing_and_reset(): void
    {
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->times(3)
            ->with($this->person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceRequest::class, $api);

        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSet('filters.parameters.requester_legal_entity', $this->legalEntity->uuid)
            ->set('filters.parameters.requester_legal_entity', (string) Str::uuid())->call('search')
            ->assertHasErrors(['filters.parameters.requester_legal_entity'])
            ->assertSee(__('device-requests.policy.patient_access_required'))
            ->set('filters.parameters.requester_legal_entity', '')->call('search')->assertHasNoErrors()
            ->call('resetFilters')->assertSet('filters.parameters.requester_legal_entity', $this->legalEntity->uuid);
    }

    public function test_unverified_or_expired_patient_approval_does_not_allow_cross_entity_search(): void
    {
        foreach ([['is_verified' => false], ['expires_at' => now()->subMinute()]] as $attributes) {
            $approval = $this->grantPatientReadAccess($attributes);
            $api = Mockery::mock(DeviceRequest::class);
            $api->shouldReceive('getBySearchParams')->once()
                ->with($this->person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])
                ->andReturn($this->deviceRequestResponse([]));
            $this->instance(DeviceRequest::class, $api);

            Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
                ->set('filters.parameters.requester_legal_entity', (string) Str::uuid())->call('search')
                ->assertHasErrors(['filters.parameters.requester_legal_entity'])
                ->assertSee(__('device-requests.policy.patient_access_required'));
            $approval->delete();
        }
    }

    public function testGeneralRegistryStillResolvesLegalEntityNamesForThePatientApi(): void
    {
        $this->grantPatientReadAccess();
        $otherEntityUuid = (string) Str::uuid();
        $repository = Mockery::mock(LegalEntityRepository::class)->makePartial();
        $repository->shouldReceive('getLegalEntitiesList')->atLeast()->once()->andReturn([
            ['uuid' => $this->legalEntity->uuid, 'name' => 'Поточна лікарня'],
            ['uuid' => $otherEntityUuid, 'name' => 'Інша лікарня'],
        ]);
        $this->instance(LegalEntityRepository::class, $repository);
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, ['page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $api->shouldReceive('getBySearchParams')->once()->ordered()
            ->with($this->person->uuid, ['requester_legal_entity' => $otherEntityUuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceRequest::class, $api);
        Livewire::test(DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->set('filters.requesterEntitySearch', 'інша лікарня')->call('search')->assertHasNoErrors()
            ->assertSet('filters.parameters.requester_legal_entity', $otherEntityUuid);
    }

    public function test_details_are_patient_scoped_and_the_existing_catalog_is_loaded_only_on_open(): void
    {
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getById')->once()->with($this->person->uuid, $this->requestId)->andReturn($this->deviceRequestResponse($this->record()));
        $this->instance(DeviceRequest::class, $api);
        $catalog = Mockery::mock(DeviceDefinition::class);
        $catalog->shouldNotReceive('getById');
        $catalog->shouldReceive('getMany')->once()->with(Mockery::on(fn (array $filters): bool => $filters['medical_program_id'] === $this->programId && $filters['classification_type_code'] === 'orthosis' && $filters['page_size'] === 10))
            ->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceDefinition::class, $catalog);
        Livewire::test(PatientDeviceRequestView::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'deviceRequest' => $this->requestId])
            ->assertSee('Загальна інформація')->assertSee('Інформація про виріб')->assertSee('Додаткова інформація')
            ->assertSee('Здатність відкриватися')->assertSee(__('device-requests.form.no'))
            ->assertSeeHtml('&lt;script&gt;reason&lt;/script&gt;')
            ->set('showDeviceCatalog', true)->assertSee(__('dictionaries.medical_device.page_title'));
    }

    public function test_draft_filter_only_returns_the_current_doctors_drafts_for_this_patient(): void
    {
        $ownDraft = DeviceRequestRequest::create(['uuid' => (string) Str::uuid(), 'employeeId' => $this->employee->id,
            'personId' => $this->person->id, 'deviceId' => (string) Str::uuid(), 'status' => 'draft', 'requestPayload' => $this->record()]);
        $otherPerson = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        DeviceRequestRequest::create(['uuid' => (string) Str::uuid(), 'employeeId' => $this->employee->id,
            'personId' => $otherPerson->id, 'deviceId' => (string) Str::uuid(), 'status' => 'draft', 'requestPayload' => $this->record()]);
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceRequest::class, $api);
        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->set('filters.parameters.status', 'draft')->call('search')->assertSet('requests', [])
            ->assertSet('drafts', fn (array $drafts): bool => array_column($drafts, 'id') === [$ownDraft->uuid]);
    }

    public function test_read_scope_without_an_active_employee_cannot_fetch_patient_requests(): void
    {
        $this->employee->update(['is_active' => false]);
        $this->user->employees()->detach();
        $this->user->unsetRelation('employees');
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldNotReceive('getBySearchParams');
        $this->instance(DeviceRequest::class, $api);
        $this->withoutMiddleware([EnsureSingleSession::class, CheckSessionToken::class]);
        $this->user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($this->user, 'ehealth')->withSession(['ehealth_legal_entity_uuid' => $this->legalEntity->uuid]);

        $this->get(route('persons.device-requests', [$this->legalEntity, $this->person]))->assertNotFound();
    }

    public function test_active_employee_of_the_current_party_can_read_requests_without_a_pivot(): void
    {
        $this->user->employees()->detach();
        $this->user->unsetRelation('employees');
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()
            ->with($this->person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])->andReturn($this->deviceRequestResponse([$this->record()]));
        $this->instance(DeviceRequest::class, $api);

        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSee('Ортез');
    }

    public function testPatientRegistryCannotSwitchOrClearThePatient(): void
    {
        $api = Mockery::mock(DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $this->instance(DeviceRequest::class, $api);
        $otherPerson = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);

        Livewire::test(PatientDeviceRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->call('openPatient', $otherPerson->id)->assertSet('personId', $this->person->id)
            ->call('clearPatient')->assertSet('personId', $this->person->id);
    }
}
