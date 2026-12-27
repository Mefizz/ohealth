<?php

declare(strict_types=1);

namespace Tests\Feature\MedicationRequest;

use App\Contracts\SignatureProvider;
use App\Livewire\DeviceRequestRequest\DeviceRequestRequestEdit;
use App\Livewire\DeviceRequestRequest\PatientDeviceRequestRequestCreate;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Relations\Party;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

/**
 * The standalone eRx / device-request forms used to submit `base64(json)` as if it were a
 * qualified electronic signature, and told the doctor it had been signed with a KEP.
 * These tests pin the corrected behaviour.
 */
class StandaloneRequestSigningTest extends TestCase
{
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected User $user;

    protected LegalEntity $legalEntity;

    protected SignatureProvider $signature;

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
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $this->travelTo(CarbonImmutable::parse('2026-10-29 23:30:00', (string) config('app.timezone')));
        $this->mockBasicDictionaries(['device_unit' => ['piece' => 'Штука', 'pair' => 'Пара']]);
        Cache::put(MedicalProgramDictionary::KEY, [], now()->addDay());
        Cache::put(MedicalProgramDictionary::KEY.':fresh', true, now()->addDay());

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Іван',
            'last_name' => 'Петренко',
            'tax_id' => '9876543210',
            'birth_date' => '1980-08-08',
            'gender' => 'MALE',
        ]);

        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'sign_' . Str::random(6) . '@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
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

        $employee = Employee::create([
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
        $this->user->employees()->attach($employee->id);

        $this->actingAs($this->user);
        $this->grantMedicalEventAbilities($this->user);

        $this->signature = Mockery::mock(SignatureProvider::class);
        $this->signature->shouldReceive('getCertificateAuthorities')->andReturn([
            ['id' => 'knedp-1', 'name' => 'Тестовий КНЕДП'],
        ]);
        $this->app->instance(SignatureProvider::class, $this->signature);
    }

    private function createDeviceEncounter(\App\Models\Person\Person $person, Employee $employee): \App\Models\MedicalEvents\Sql\Encounter
    {
        $encounter = \App\Models\MedicalEvents\Sql\Encounter::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $person->id, 'status' => 'finished',
            'episode_id' => \App\Models\MedicalEvents\Sql\Identifier::create(['value' => (string) Str::uuid()])->id,
            'performer_id' => \App\Models\MedicalEvents\Sql\Identifier::create(['value' => $employee->uuid])->id,
            'class_id' => \App\Models\MedicalEvents\Sql\Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => \App\Models\MedicalEvents\Sql\CodeableConcept::create()->id, 'ehealth_inserted_at' => now(),
        ]);
        MedicalEventsRepository::period()->sync($encounter, [
            'start' => now()->subHour()->utc()->toIso8601String(),
            'end' => now()->utc()->toIso8601String(),
        ]);

        return $encounter;
    }

    public function test_assistant_with_write_scope_cannot_prescribe_devices(): void
    {
        $this->grantMedicalEventAbilities($this->user);
        $employee = $this->user->employees()->firstOrFail();
        $employee->employeeType = 'ASSISTANT';
        $employee->save();
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(DeviceRequestLifecycleService::class)->authorizeAction($this->legalEntity, 'device_request:write');
    }

    public function test_encounter_actions_keep_device_prescribing_and_composition_link_after_ui_update(): void
    {
        $person = \App\Models\Person\Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $employee = $this->user->employees()->firstOrFail();
        $encounter = $this->createDeviceEncounter($person, $employee);

        Livewire::test(DeviceEncounterActionsHarness::class, ['personId' => $person->id, 'encounterId' => $encounter->id])
            ->assertSeeHtml('href="'.route('persons.encounters.device-requests.create', [$this->legalEntity, $person, $encounter]).'"')
            ->assertSeeHtml('href="/review/composition/create"')
            ->assertSee(__('device-requests.add_request'));
    }

    public function test_encounter_actions_keep_patient_registry_context_for_readers_and_disable_unavailable_composition(): void
    {
        $employee = $this->user->employees()->firstOrFail();
        $employee->update(['employee_type' => 'ASSISTANT']);
        $person = \App\Models\Person\Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);

        Livewire::test(DeviceEncounterActionsHarness::class, ['personId' => $person->id, 'compositionUrl' => null])
            ->assertDontSee('/device-requests/create')
            ->assertSeeHtml('href="'.route('persons.device-requests', ['legalEntity' => $this->legalEntity, 'person' => $person->id]).'"')
            ->assertSeeHtml('disabled')
            ->assertSee(__('encounters.medical_report_creation_unavailable'));
    }

    public function test_encounter_actions_disable_device_requests_for_preperson_without_route_error(): void
    {
        Livewire::test(DeviceEncounterActionsHarness::class, ['personId' => null, 'compositionUrl' => null])
            ->assertStatus(200)
            ->assertDontSee('/device-requests/create')
            ->assertSeeHtml('title="'.e(__('encounters.device_requests_unavailable')).'"')
            ->assertSee(__('encounters.open_device_requests'));
    }

    public function test_device_policy_requires_matching_team_scope_and_active_prescriber(): void
    {
        $model = \App\Models\MedicalEvents\Sql\DeviceRequestRequest::class;
        $this->assertTrue($this->user->can('create', $model));
        $this->assertTrue($this->user->can('viewAny', $model));
        $this->assertFalse($this->user->can('perform', [$model, 'unrelated:write']));
        $this->assertFalse($this->user->can('perform', [$model, 'device_request:revoke']));
        $this->assertSame(404, \Illuminate\Support\Facades\Gate::inspect('perform', [$model, 'device_request:revoke'])->status());
        setPermissionsTeamId($this->legalEntity->id + 1000);
        $this->assertFalse($this->user->can('create', $model));
        $this->assertFalse($this->user->can('viewAny', $model));
        setPermissionsTeamId($this->legalEntity->id);
        $this->user->employees()->firstOrFail()->update(['is_active' => false]);
        $this->assertFalse($this->user->can('create', $model));
    }

    public function testDevicePolicyDeniesRequestsWithoutLegalEntityContext(): void
    {
        $this->app->forgetInstance('legalEntity');
        $model = \App\Models\MedicalEvents\Sql\DeviceRequestRequest::class;
        $this->assertFalse($this->user->can('viewAny', $model));
        $this->assertFalse($this->user->can('create', $model));
        $this->assertSame(404, \Illuminate\Support\Facades\Gate::inspect('viewAny', $model)->status());
    }

    public static function deniedDeviceRoutes(): array
    {
        return [
            ['device-requests.index', 'device_request:read'],
            ['persons.device-requests', 'device_request:read'],
            ['persons.device-requests.view', 'device_request:read'],
            ['persons.device-requests.create', 'device_request:write'],
            ['persons.device-requests.edit', 'device_request:write'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('deniedDeviceRoutes')]
    public function testDeviceRouteRejectsMissingPermissionBeforeMountAndApi(string $routeName, string $scope): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([
            \App\Http\Middleware\Authenticate::class,
            \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
            \App\Http\Middleware\EnsureSingleSession::class,
            \App\Classes\eHealth\Middleware\CheckSessionToken::class,
        ]);
        $this->grantMedicalEventAbilities($this->user, ['patient_summary:read']);
        $this->user->revokePermissionTo($scope);
        $this->user->unsetRelation('permissions')->unsetRelation('roles');
        $this->assertTrue($this->user->can('access', $this->legalEntity));
        $this->assertTrue($this->user->can('view', \App\Models\Person\Person::class));
        $this->assertFalse($this->user->can($scope));
        $api = Mockery::mock(\App\Classes\eHealth\Api\Patient\DeviceRequest::class);
        $api->shouldNotReceive('getBySearchParams');
        $this->instance(\App\Classes\eHealth\Api\Patient\DeviceRequest::class, $api);
        $component = Mockery::mock(\App\Livewire\DeviceRequest\DeviceRequestIndex::class)->makePartial();
        $component->shouldNotReceive('mount');
        $this->instance(\App\Livewire\DeviceRequest\DeviceRequestIndex::class, $component);
        foreach ([PatientDeviceRequestRequestCreate::class, DeviceRequestRequestEdit::class] as $page) {
            $form = Mockery::mock($page)->makePartial();
            $form->shouldNotReceive('mount');
            $this->instance($page, $form);
        }
        $person = \App\Models\Person\Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $parameters = ['legalEntity' => $this->legalEntity];
        if ($routeName !== 'device-requests.index') {
            $parameters['person'] = $person;
        }

        if (in_array($routeName, ['persons.device-requests.view', 'persons.device-requests.edit'], true)) {
            $parameters['deviceRequest'] = (string) Str::uuid();
        }

        $this->get(route($routeName, $parameters))->assertNotFound();
    }

    public function testDeviceAuthorizationRejectsAnotherEntityArgumentDespiteCurrentEntityPermission(): void
    {
        $otherEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'status' => 'ACTIVE']);
        $this->assertTrue($this->user->can('create', \App\Models\MedicalEvents\Sql\DeviceRequestRequest::class));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(DeviceRequestLifecycleService::class)->authorizeAction($otherEntity, 'device_request:write');
    }

    public function test_assistant_with_extra_write_scope_can_still_open_device_registry(): void
    {
        $this->grantMedicalEventAbilities($this->user);
        $employee = $this->user->employees()->firstOrFail();
        $employee->employeeType = 'ASSISTANT';
        $employee->save();
        $person = \App\Models\Person\Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $response = Mockery::mock(\App\Classes\eHealth\EHealthResponse::class);
        $response->shouldReceive('getData')->andReturn([]);
        $response->shouldReceive('getPaging')->andReturn(['total_pages' => 1]);
        $api = Mockery::mock(\App\Classes\eHealth\Api\Patient\DeviceRequest::class);
        $api->shouldReceive('getBySearchParams')->twice()
            ->with($person->uuid, ['requester_legal_entity' => $this->legalEntity->uuid, 'page' => 1])->andReturn($response);
        $this->instance(\App\Classes\eHealth\Api\Patient\DeviceRequest::class, $api);
        Livewire::test(\App\Livewire\DeviceRequest\DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity, 'person' => $person])
            ->assertSet('legalEntityId', $this->legalEntity->id)
            ->assertSet('personId', $person->id)
            ->assertSet('filters.parameters.requester_legal_entity', $this->legalEntity->uuid)
            ->call('search', false)
            ->assertSet('drafts', [])
            ->assertHasNoErrors();
    }

    public function test_device_registry_patient_cannot_be_changed_by_livewire_payload(): void
    {
        $component = Livewire::test(\App\Livewire\DeviceRequest\DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity]);

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $component->set('personId', 999);
    }

    public function test_device_registry_renders_raw_api_search_results_and_opens_details_by_resource_id(): void
    {
        $person = \App\Models\Person\Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $requestId = (string) Str::uuid();
        $record = ['id' => $requestId, 'status' => 'active', 'intent' => 'order', 'requisition' => 'ABCD-1234-5678-9012'];
        config(['ehealth.api.domain' => 'https://ehealth.example']);
        \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use ($person, $record, $requestId) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/api/patients/'.$person->uuid.'/device_requests') {
                return \Illuminate\Support\Facades\Http::response(['data' => [$record], 'paging' => ['page_number' => 1, 'total_pages' => 1]], 200);
            }
            if ($path === '/api/patients/'.$person->uuid.'/device_requests/'.$requestId) {
                return \Illuminate\Support\Facades\Http::response(['data' => $record], 200);
            }

            throw new \RuntimeException('Unexpected eHealth request: '.$path);
        });
        $factory = \Illuminate\Support\Facades\Http::getFacadeRoot();
        $this->app->bind(\App\Classes\eHealth\Api\Patient\DeviceRequest::class, static function () use ($factory) {
            $api = new \App\Classes\eHealth\Api\Patient\DeviceRequest($factory);
            $api->stub((function () {
                return $this->stubCallbacks;
            })->call($factory));
            $api->preventStrayRequests();

            return $api;
        });

        Livewire::test(\App\Livewire\DeviceRequest\DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity, 'person' => $person])
            ->assertSet('requests.0.id', $requestId)
            ->assertSee($record['requisition'])
            ->assertSeeHtml("wire:click=\"showDetails('{$requestId}')\"")
            ->call('showDetails', $requestId)
            ->assertSet('selectedId', $requestId)
            ->assertHasNoErrors();

        \Illuminate\Support\Facades\Http::assertSentCount(2);
        \Illuminate\Support\Facades\Http::assertSent(static fn (\Illuminate\Http\Client\Request $request): bool =>
            $request->method() === 'GET' && parse_url($request->url(), PHP_URL_PATH) === '/api/patients/'.$person->uuid.'/device_requests/'.$requestId);
    }

    public function test_device_registry_entity_cannot_be_changed_by_livewire_payload(): void
    {
        $component = Livewire::test(\App\Livewire\DeviceRequest\DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity]);

        $this->expectException(\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException::class);
        $component->set('legalEntityId', $this->legalEntity->id + 1);
    }

    public function test_device_registry_rechecks_policy_on_livewire_actions(): void
    {
        $this->withoutVite();

        $component = Livewire::test(\App\Livewire\DeviceRequest\DeviceRequestIndex::class, ['legalEntity' => $this->legalEntity]);
        $this->user->employees()->firstOrFail()->update(['is_active' => false]);

        $component->call('searchPatients')->assertStatus(200)
            ->assertSee(__('device-requests.policy.perform'));
    }

    public function test_doctor_can_write_only_in_the_current_permission_team(): void
    {
        $this->grantMedicalEventAbilities($this->user);
        $service = app(DeviceRequestLifecycleService::class);
        $this->assertSame($this->user->employees()->firstOrFail()->id, $service->authorizeAction($this->legalEntity, 'device_request:write')->id);
        setPermissionsTeamId($this->legalEntity->id + 1000);
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        $service->authorizeAction($this->legalEntity, 'device_request:write');
    }
}

class DeviceEncounterActionsHarness extends \Livewire\Component
{
    public ?int $personId = null;

    public int $encounterId = 17;

    public bool $isFinished = true;

    public ?string $compositionUrl = '/review/composition/create';

    #[\Livewire\Attributes\Computed]
    public function createCompositionFromEncounterUrl(): ?string
    {
        return $this->compositionUrl;
    }

    public function render()
    {
        return view('livewire.encounter-package.parts.additional-actions', [
            'isReadonly' => true,
            'footerItems' => [
                ['id' => 'medical-reports', 'label' => __('patients.medical_reports'), 'icon' => 'book-open'],
                ['id' => 'device-requests', 'label' => __('encounters.device_requests'), 'icon' => 'equipment'],
            ],
        ]);
    }
}
