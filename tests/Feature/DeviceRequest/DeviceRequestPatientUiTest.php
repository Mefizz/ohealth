<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Classes\eHealth\Api\Patient\DeviceRequest as DeviceRequestApi;
use App\Contracts\SignatureProvider;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Livewire\DeviceRequest\DeviceRequestIndex;
use App\Livewire\Person\Records\PatientPrescriptionRequests;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\Relations\Party;
use App\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\TestCase;

class DeviceRequestPatientUiTest extends TestCase
{
    use BuildsDeviceRequestResponses;
    use DatabaseTransactions;

    private LegalEntity $legalEntity;
    private Person $person;
    private DeviceRequestApi $api;
    private string $requestUuid;
    private bool $canReadRequests = true;
    private bool $canSearchPatients = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->legalEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'status' => 'ACTIVE']);
        $this->instance('legalEntity', $this->legalEntity);
        $this->person = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $this->person->names()->create(['first_name' => 'Тест', 'last_name' => 'Пацієнт', 'language' => 'uk']);
        $party = Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Doctor']);
        $this->actingAs(User::create(['email' => Str::random(12).'@example.com', 'password' => 'unused', 'party_id' => $party->id]));
        $employee = Employee::create(['uuid' => (string) Str::uuid(), 'party_id' => $party->id, 'legal_entity_id' => $this->legalEntity->id,
            'employee_type' => 'DOCTOR', 'status' => 'APPROVED', 'is_active' => true, 'position' => 'P1', 'start_date' => now()->toDateString()]);
        Approval::create(['uuid' => (string) Str::uuid(), 'approvable_type' => Person::class, 'approvable_id' => $this->person->id,
            'granted_to_id' => Identifier::create(['value' => $employee->uuid])->id, 'granted_to_type' => 'employee',
            'status' => 'active', 'is_verified' => true, 'expires_at' => now()->addHour(), 'access_level' => 'read']);
        Gate::before(function (User $user, string $ability, array $arguments): ?bool {
            if ($ability === 'limitedAction') {
                return false;
            }
            if ($ability === 'create') {
                return false;
            }
            if ($ability === 'viewAny' && ($arguments[0] ?? null) === \App\Models\MedicalEvents\Sql\DeviceRequestRequest::class) {
                return $this->canReadRequests;
            }
            if ($ability === 'viewAny' && ($arguments[0] ?? null) === Person::class) {
                return $this->canSearchPatients;
            }

            return true;
        });
        $signer = Mockery::mock(SignatureProvider::class);
        $signer->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $this->instance(SignatureProvider::class, $signer);
        $this->api = Mockery::mock(DeviceRequestApi::class);
        $this->api->shouldReceive('getBySearchParams')->andReturn($this->deviceRequestResponse([]))->byDefault();
        $this->instance(DeviceRequestApi::class, $this->api);
        $this->requestUuid = (string) Str::uuid();
        $this->api->shouldReceive('getById')->with($this->person->uuid, $this->requestUuid)
            ->andReturn($this->deviceRequestResponse(['id' => $this->requestUuid, 'status' => 'active', 'requisition' => 'TEST-REQUEST']));
    }

    public function testPatientNavigationContainsAuthorizedRequestTabAndNotTheStub(): void
    {
        $this->patientComponent()->assertSee(__('device-requests.labels.patient_tab'))
            ->assertSee(route('persons.device-requests', [$this->legalEntity, 'person' => $this->person->id]), false)
            ->assertDontSee(__('patients.prescription_requests'));

        $this->canReadRequests = false;
        $this->patientComponent()->assertDontSeeHtml('href="'.route('persons.device-requests', [$this->legalEntity, 'person' => $this->person->id]).'"');
    }

    public function testLegacyPrescriptionPageOffersAnAuthorizedPatientRequestButton(): void
    {
        $parameters = ['legalEntity' => $this->legalEntity, 'personId' => $this->person->id];
        Livewire::test(PatientPrescriptionRequests::class, $parameters)
            ->assertSee(route('persons.device-requests', [$this->legalEntity, 'person' => $this->person->id]), false)
            ->assertSeeHtml('class="button-primary px-5 py-2 text-sm whitespace-nowrap"');

        $this->canReadRequests = false;
        Livewire::test(PatientPrescriptionRequests::class, $parameters)
            ->assertDontSee(__('device-requests.labels.patient_tab'));
    }

    public function testPatientSearchDoesNotDefaultToCurrentDoctorOrClinic(): void
    {
        $remote = ['id' => (string) Str::uuid(), 'status' => 'active', 'requisition' => 'OTHER-CLINIC',
            
            'requester' => ['display_value' => 'Інший лікар', ...$this->deviceReference('employee', (string) Str::uuid())],
            'requester_legal_entity' => ['display_value' => 'Інший заклад', ...$this->deviceReference('legal_entity', (string) Str::uuid())]];
        $this->api->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, ['page' => 1])
            ->andReturn($this->deviceRequestResponse([$remote]));

        $this->patientComponent()->assertSet('isPatientFixed', true)
            ->assertSet('filters.parameters.requester_legal_entity', '')->assertSet('filters.parameters.requester', '')
            ->assertSee('OTHER-CLINIC')->assertSee('Інший лікар')->assertSee('Інший заклад');
    }

    public function testSidebarOffersGeneralSearchOnlyWithDeviceRequestReadPermission(): void
    {
        $this->legalEntity->setRelation('type', new \App\Models\LegalEntityType(['name' => 'PRIMARY_CARE']));
        $url = route('device-requests.index', [$this->legalEntity]);
        Livewire::test(\App\Livewire\Components\Sidebar::class)->assertSeeHtml('href="'.$url.'"');
        $this->canReadRequests = false;
        Livewire::test(\App\Livewire\Components\Sidebar::class)->assertDontSeeHtml('href="'.$url.'"');
        $this->canReadRequests = true;
        $this->canSearchPatients = false;
        Livewire::test(\App\Livewire\Components\Sidebar::class)->assertDontSeeHtml('href="'.$url.'"');
    }

    public function testEveryDocumentedSearchFilterIsForwardedOnlyForTheLockedPatient(): void
    {
        $component = $this->patientComponent();
        $filters = [
            'requester_legal_entity' => (string) Str::uuid(), 'requester' => (string) Str::uuid(),
            'status' => 'completed', 'code' => '0', 'code_reference' => (string) Str::uuid(),
            'context_episode_id' => (string) Str::uuid(), 'encounter' => (string) Str::uuid(),
            'program' => (string) Str::uuid(), 'based_on' => (string) Str::uuid(),
            'priority' => 'routine', 'performer' => (string) Str::uuid(),
        ];
        foreach (['authored_on', 'occurrence_period_start', 'occurrence_period_end'] as $date) {
            $filters[$date.'_from'] = '2026-10-01T09:00:00+00:00';
            $filters[$date.'_to'] = '2026-10-21T09:00:00+00:00';
        }
        $this->api->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, $filters + ['page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $component->set('filters.requesterEntitySearch', $filters['requester_legal_entity'])
            ->set('filters.parameters', $filters + ['person_id' => (string) Str::uuid(), 'unknown' => 'ignored'])
            ->call('search')->assertHasNoErrors();
    }

    public function testClinicNameFilterUsesTheSelectedClinicUuidForTheLockedPatient(): void
    {
        $otherClinic = LegalEntity::create(['uuid' => (string) Str::uuid(), 'status' => 'ACTIVE', 'beneficiary' => 'Інший заклад']);
        $component = $this->patientComponent();
        $this->api->shouldReceive('getBySearchParams')->once()
            ->with($this->person->uuid, ['requester_legal_entity' => $otherClinic->uuid, 'page' => 1])
            ->andReturn($this->deviceRequestResponse([]));

        $component->assertSeeHtml('list="device-request-entities"')
            ->set('filters.requesterEntitySearch', 'інший ЗАКЛАД')->call('search')->assertHasNoErrors()
            ->assertSet('filters.parameters.requester_legal_entity', $otherClinic->uuid)
            ->assertSet('personId', $this->person->id);
    }

    public function testUnknownClinicNameDoesNotCallTheApi(): void
    {
        $component = $this->patientComponent();
        $this->api->shouldNotReceive('getBySearchParams');

        $component->set('filters.requesterEntitySearch', 'Невідомий заклад')->call('search')
            ->assertHasErrors(['filters.requesterEntitySearch']);
    }

    public function testInvalidFilterAndReversedDateRangeDoNotCallTheApi(): void
    {
        $component = $this->patientComponent();
        $this->api->shouldNotReceive('getBySearchParams');
        $component->set('filters.parameters.requester', 'invalid')->call('search')->assertHasErrors(['filters.parameters.requester']);
        $component->set('filters.parameters.requester', '')
            ->set('filters.parameters.authored_on_from', '2026-10-21')->set('filters.parameters.authored_on_to', '2026-10-01')
            ->call('search')->assertHasErrors(['filters.parameters.authored_on_to']);
    }

    public function testPatientCardCannotSwitchItsLockedPatient(): void
    {
        $component = $this->patientComponent();
        $otherPerson = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $this->api->shouldNotReceive('getBySearchParams');

        foreach (['openPatient' => [$otherPerson->id], 'searchPatients' => [], 'clearPatient' => []] as $action => $arguments) {
            $component->call($action, ...$arguments)->assertStatus(200)
                ->assertSet('personId', $this->person->id)->assertSet('isPatientFixed', true)
                ->assertSet('patients', []);
        }
    }

    public function testGeneralRegistryRequiresPatientAndClearsPreviousPatientData(): void
    {
        $this->api->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, ['page' => 1])
            ->andReturn($this->deviceRequestResponse([['id' => $this->requestUuid, 'status' => 'active', 'requisition' => 'PATIENT-ONLY']]));
        $component = Livewire::test(DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity])
            ->assertSet('personId', null)->assertSet('isPatientFixed', false)
            ->assertSee(__('device-requests.labels.patient_required_hint'));
        $component->set('filters.patientSearch', 'Пацієнт')->call('searchPatients')->assertCount('patients', 1)
            ->call('openPatient', $this->person->id)->assertSet('personId', $this->person->id)
            ->assertSee('PATIENT-ONLY')->assertDontSeeHtml('summary-tab-active')
            ->assertSeeHtml(route('persons.device-requests.view', [$this->legalEntity, 'person' => $this->person, 'deviceRequest' => $this->requestUuid]))
            ->call('clearPatient')->assertSet('personId', null)->assertSet('requests', [])
            ->assertDontSee('PATIENT-ONLY');
    }

    public function testPatientRoutesAreCanonicalAndTheRegistryHasItsOwnRoute(): void
    {
        $this->assertStringEndsWith('/persons/'.$this->person->id.'/device-requests', route('persons.device-requests', [$this->legalEntity, $this->person]));
        $this->assertStringEndsWith('/persons/'.$this->person->id.'/device-requests/create', route('persons.device-requests.create', [$this->legalEntity, $this->person]));
        $this->assertStringEndsWith('/device-requests', route('device-requests.index', [$this->legalEntity]));
        $this->assertNull(app('router')->getRoutes()->getByName('device-requests.create'));
        $middleware = app('router')->getRoutes()->getByName('persons.device-requests')->gatherMiddleware();
        $this->assertContains('can:viewAny,'.\App\Models\MedicalEvents\Sql\DeviceRequestRequest::class, $middleware);
        $registryMiddleware = app('router')->getRoutes()->getByName('device-requests.index')->gatherMiddleware();
        $this->assertContains('can:viewAny,'.\App\Models\MedicalEvents\Sql\DeviceRequestRequest::class, $registryMiddleware);
        $this->assertContains('can:viewAny,'.Person::class, $registryMiddleware);
    }

    public function testPatientSurnameSearchIsCaseInsensitive(): void
    {
        Livewire::test(DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity])
            ->set('filters.patientSearch', 'пацієнт')->call('searchPatients')
            ->assertCount('patients', 1);
    }

    public function testFilterResetClearsFormValuesAndKeepsThePatient(): void
    {
        $component = $this->patientComponent();
        $this->api->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, ['page' => 1])
            ->andReturn($this->deviceRequestResponse([]));
        $component->set('filters.parameters.requester', (string) Str::uuid())
            ->set('filters.requesterEntitySearch', (string) Str::uuid())
            ->set('filters.parameters.authored_on_from', '2026-10-20')
            ->call('resetFilters')->assertSet('filters.parameters.requester', '')
            ->assertSet('filters.requesterEntitySearch', '')
            ->assertSet('filters.parameters.requester_legal_entity', '')
            ->assertSet('filters.parameters.authored_on_from', '')
            ->assertSet('personId', $this->person->id)->assertHasNoErrors();
    }

    public function testDraftStatusCannotBeSentAsARemoteSearchFilter(): void
    {
        $component = $this->patientComponent();
        $this->api->shouldNotReceive('getBySearchParams');
        $component->set('filters.parameters.status', 'draft')->call('search')
            ->assertHasErrors(['filters.parameters.status']);
    }

    public function testRemoteAccessDeniedIsDifferentFromLocalRouteAuthorization(): void
    {
        $this->api->shouldReceive('getBySearchParams')->once()
            ->andThrow(new EHealthResponseException(new \Illuminate\Http\Client\Response(
                new Response(403, ['Content-Type' => 'application/json'], json_encode([
                    'error' => ['message' => 'Access denied'],
                ], JSON_THROW_ON_ERROR))
            )));

        $this->patientComponent()->assertStatus(200)->assertSet('requests', [])
            ->assertSee(__('errors.ehealth.messages.access_denied'));
    }

    private function patientComponent(): \Livewire\Features\SupportTesting\Testable
    {
        return Livewire::test(DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person]);
    }
}
