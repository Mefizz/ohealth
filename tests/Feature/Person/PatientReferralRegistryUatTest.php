<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Livewire\Person\Records\PatientReferrals;
use App\Livewire\ServiceRequest\ServiceRequestCancellation;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Repositories\MedicalEvents\DeviceRequestRequestRepository;
use App\Repositories\MedicalEvents\ServiceRequestRequestRepository;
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
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture();
        $encounterId = 987654;
        $this->mock(ServiceRequestRequestRepository::class)->shouldReceive('completionStates')->andReturn([])->getMock()->shouldReceive('searchByPersonId')->once()->andReturn([
            ['uuid' => (string) Str::uuid(), 'id' => 123, 'kind' => 'service_request', 'encounterId' => $encounterId, 'basisLabel' => 'Test encounter', 'canSign' => true],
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
