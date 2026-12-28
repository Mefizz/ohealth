<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Livewire\Person\Records\PatientReferrals;
use App\Livewire\ServiceRequest\ServiceRequestCancellation;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\DeviceRequestRequestRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class PatientReferralRegistryUatTest extends TestCase
{
    use CompositionTestFixtures;
    use DatabaseTransactions {
        beginDatabaseTransaction as beginIsolatedTransaction;
    }
    use UsesCompositionDictionaries;

    public function beginDatabaseTransaction(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('testing', DB::connection()->getDatabaseName());
        $this->beginIsolatedTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('uk');
        Http::preventStrayRequests();
    }

    public function test_referral_encounter_links_use_the_required_route_parameter(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture(
            scopes: ['service_request:read', 'patient_summary:read'],
        );
        $encounter = Encounter::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $person->id, 'status' => 'finished',
            'episode_id' => Identifier::create(['value' => (string) Str::uuid()])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
        ]);
        $encounterId = $encounter->id;
        ServiceRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $person->id, 'employee_id' => $employee->id, 'status' => 'draft',
            'service_id' => 'synthetic-service', 'context_id' => Identifier::create(['value' => $encounter->uuid])->id,
        ]);
        $this->mock(DeviceRequestRequestRepository::class)->shouldReceive('searchByPersonId')->once()->andReturn([]);

        Livewire::test(PatientReferrals::class, ['legalEntity' => $legalEntity, 'personId' => $person->id])
            ->assertOk()
            ->assertSee(route('persons.encounters.edit', ['legalEntity' => $legalEntity, 'person' => $person->id, 'encounter' => $encounterId]), false);
    }

    public function test_active_device_request_is_cancelled_only_in_the_device_registry(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture();
        $device = DeviceRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'personId' => $person->id, 'employeeId' => $employee->id, 'deviceId' => 'synthetic-device', 'quantity' => 1, 'status' => 'active',
        ]);

        Livewire::test(PatientReferrals::class, ['legalEntity' => $legalEntity, 'personId' => $person->id])
            ->assertSeeHtml(route('persons.device-requests', ['legalEntity' => $legalEntity, 'person' => $person->id]))
            ->assertDontSeeHtml("\$dispatch('cancel-service-request', { uuid: '{$device->uuid}' })");

        Livewire::test(ServiceRequestCancellation::class, ['personId' => $person->id])
            ->dispatch('cancel-service-request', uuid: $device->uuid)
            ->assertSet('showSignatureModal', false);
    }
}
