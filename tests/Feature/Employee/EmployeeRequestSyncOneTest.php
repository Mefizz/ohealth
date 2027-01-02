<?php

declare(strict_types=1);

namespace Tests\Feature\Employee;

use App\Classes\eHealth\Api\EmployeeRequest as EmployeeRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Livewire\EmployeeRequest\EmployeeRequestIndex;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\Revision;
use App\Repositories\EmployeeRepository;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EmployeeRequestSyncOneTest extends TestCase
{
    use DatabaseTransactions;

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

    private function makeLegalEntity(): LegalEntity
    {
        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        return LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
    }

    private function makePendingRequest(LegalEntity $legalEntity, array $overrides = []): EmployeeRequest
    {
        $request = EmployeeRequest::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'legal_entity_id' => $legalEntity->id,
            'status' => RequestStatus::NEW,
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
            'email' => 'doc@example.com',
        ], $overrides));

        $revision = new Revision([
            'status' => RevisionStatus::PENDING,
            'data' => [
                'party' => [
                    'tax_id' => '1234567890',
                    'first_name' => 'Test',
                    'last_name' => 'Doctor',
                    'second_name' => null,
                ],
                'employee' => [
                    'position' => 'P1',
                    'employee_type' => 'DOCTOR',
                    'start_date' => '2024-01-10',
                ],
            ],
        ]);
        $request->revision()->save($revision);
        $request->load('revision');

        return $request;
    }

    /**
     * Calls the protected single-request sync of the employee request index component.
     */
    private function syncPendingRequest(EmployeeRequest $request, LegalEntity $legalEntity, ?EmployeeRequestIndex $component = null): array
    {
        return (fn (): array => $this->syncPendingRequest($request, $legalEntity))->call($component ?? new EmployeeRequestIndex());
    }

    /**
     * Returns a partial component mock whose eHealth employee search can be stubbed.
     */
    private function componentMock(): MockInterface
    {
        return Mockery::mock(EmployeeRequestIndex::class)->makePartial()->shouldAllowMockingProtectedMethods();
    }

    /**
     * Binds an employee repository that passes applyApprovedRequest calls to the callback instead of applying them.
     */
    private function fakeApplyApprovedRequest(Closure $onApply): void
    {
        $this->instance(EmployeeRepository::class, new readonly class($onApply) extends EmployeeRepository {
            public function __construct(public Closure $onApply)
            {
            }

            public function applyApprovedRequest(EmployeeRequest $request, array $eHealthData, ?array $employeeDetails = null): void
            {
                ($this->onApply)($request, $eHealthData);
            }
        });
    }

    #[Test]
    public function sync_fails_when_request_is_not_pending(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity, [
            'status' => RequestStatus::APPROVED,
        ]);

        $result = $this->syncPendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequest::SYNC_FAILED, $result['outcome']);
    }

    #[Test]
    public function sync_fails_without_session_token(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->forget(config('ehealth.api.oauth.bearer_token'));

        $result = $this->syncPendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequest::SYNC_FAILED, $result['outcome']);
    }

    #[Test]
    public function sync_marks_rejected_remote_request(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'REJECTED',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $result = $this->syncPendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequest::SYNC_REJECTED, $result['outcome']);
        $this->assertSame(RequestStatus::REJECTED, $request->fresh()->status);
    }

    #[Test]
    public function sync_marks_expired_remote_request(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'EXPIRED',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $result = $this->syncPendingRequest($request, $legalEntity);

        $this->assertSame(EmployeeRequest::SYNC_EXPIRED, $result['outcome']);
        $this->assertSame(RequestStatus::EXPIRED, $request->fresh()->status);
    }

    #[Test]
    public function sync_returns_pending_when_remote_still_new_without_employee(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'NEW',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $component = $this->componentMock();
        $component->shouldNotReceive('fetchApprovedEmployee');

        $result = $this->syncPendingRequest($request, $legalEntity, $component);

        $this->assertSame(EmployeeRequest::SYNC_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
    }

    #[Test]
    public function sync_returns_pending_when_remote_still_new_even_if_approved_employee_exists(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'NEW',
            // Edit flow: employee already exists, but request is not email-confirmed yet.
            'employee_id' => (string) Str::uuid(),
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $component = $this->componentMock();
        $component->shouldNotReceive('fetchApprovedEmployee');
        $applied = 0;
        $this->fakeApplyApprovedRequest(function () use (&$applied): void {
            $applied++;
        });

        $result = $this->syncPendingRequest($request, $legalEntity, $component);

        $this->assertSame(0, $applied);

        $this->assertSame(EmployeeRequest::SYNC_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
    }

    #[Test]
    public function sync_returns_pending_when_remote_still_signed(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'SIGNED',
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $component = $this->componentMock();
        $component->shouldNotReceive('fetchApprovedEmployee');

        $result = $this->syncPendingRequest($request, $legalEntity, $component);

        $this->assertSame(EmployeeRequest::SYNC_PENDING, $result['outcome']);
        $this->assertSame(RequestStatus::NEW, $request->fresh()->status);
    }

    #[Test]
    public function sync_applies_when_employee_list_search_resolves_uuid(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $employeeUuid = (string) Str::uuid();
        $updatedAt = '2024-06-15T12:00:00Z';

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'APPROVED',
            'legal_entity_id' => $legalEntity->uuid,
            'position' => 'P1',
            'employee_type' => 'DOCTOR',
            'start_date' => '2024-01-10',
            'updated_at' => $updatedAt,
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $component = $this->componentMock();
        $component->shouldReceive('employeeUuidByRequest')->once()->andReturnNull();
        $component->shouldReceive('fetchApprovedEmployee')->once()->andReturn([
            'uuid' => $employeeUuid,
            'status' => 'APPROVED',
        ]);
        $component->shouldReceive('fetchEmployeeDetails')->once()->andReturnNull();
        $applied = 0;
        $this->fakeApplyApprovedRequest(
            function (EmployeeRequest $req, array $payload) use ($request, $employeeUuid, $updatedAt, &$applied): void {
                $this->assertTrue($req->is($request)
                    && ($payload['employee_id'] ?? null) === $employeeUuid
                    && ($payload['status'] ?? null) === 'APPROVED'
                    && ($payload['updated_at'] ?? null) === $updatedAt);
                $applied++;
            }
        );

        $result = $this->syncPendingRequest($request, $legalEntity, $component);

        $this->assertSame(1, $applied);

        $this->assertSame(EmployeeRequest::SYNC_APPROVED, $result['outcome']);
    }

    #[Test]
    public function sync_fails_when_create_cannot_resolve_employee_without_list_match(): void
    {
        $legalEntity = $this->makeLegalEntity();
        $request = $this->makePendingRequest($legalEntity);
        session()->put(config('ehealth.api.oauth.bearer_token'), 'test-token');

        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn([
            'uuid' => $request->uuid,
            'status' => 'APPROVED',
            'updated_at' => '2024-06-15T12:00:00Z',
            // getDetails must not be treated as a source of employee_id
            'employee_id' => (string) Str::uuid(),
        ]);

        $api = Mockery::mock(EmployeeRequestApi::class);
        $api->shouldReceive('getDetails')->once()->with($request->uuid)->andReturn($response);
        $this->instance(EmployeeRequestApi::class, $api);

        $component = $this->componentMock();
        $component->shouldReceive('employeeUuidByRequest')->once()->andReturnNull();
        $component->shouldReceive('fetchApprovedEmployee')->once()->andReturn(null);
        $component->shouldNotReceive('fetchEmployeeDetails');
        $applied = 0;
        $this->fakeApplyApprovedRequest(function () use (&$applied): void {
            $applied++;
        });

        $result = $this->syncPendingRequest($request, $legalEntity, $component);

        $this->assertSame(0, $applied);

        $this->assertSame(EmployeeRequest::SYNC_EMPLOYEE_NOT_FOUND, $result['outcome']);
    }
}
