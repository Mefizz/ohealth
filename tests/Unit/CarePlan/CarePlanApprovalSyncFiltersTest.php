<?php

declare(strict_types=1);

namespace Tests\Unit\CarePlan;

use App\Classes\eHealth\Api\Approval as ApprovalApi;
use App\Classes\eHealth\Api\Responses\Collections\ApprovalDetails;
use App\Classes\eHealth\Api\Responses\Collections\ApprovalGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Models\CarePlan;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use GuzzleHttp\Psr7\Response;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Models\Person\Person;
use App\Models\Relations\Party;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use ReflectionMethod;
use Tests\Concerns\SyncsCarePlanApprovals;
use Tests\TestCase;

/**
 * Get approvals must send granted_resource_type + granted_resources filters.
 *
 * @see https://e-health-ua.atlassian.net/wiki/spaces/EH/pages/2115600961/Get+approvals
 */
class CarePlanApprovalSyncFiltersTest extends TestCase
{
    use DatabaseTransactions;
    use SyncsCarePlanApprovals;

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

    public function test_sync_approvals_passes_get_approvals_resource_filters(): void
    {
        $carePlan = $this->makeCarePlan();

        $api = $this->mockApi();
        $api->shouldReceive('getPatientApprovals')
            ->once()
            ->with($carePlan->person->uuid, [
                'granted_resource_type' => 'care_plan',
                'granted_resources' => $carePlan->uuid,
                'page' => 1,
            ])
            ->andReturn($this->approvalPage([]));

        $this->syncCarePlanApprovals($carePlan);
    }

    public static function revokedStatuses(): array
    {
        return [
            'terminated' => ['terminated', 'terminated'],
            'inactive' => ['inactive', 'inactive'],
            'unknown' => ['unrecognized', 'pending'],
        ];
    }

    #[DataProvider('revokedStatuses')]
    public function test_remote_status_takes_precedence_over_historical_verification(string $remoteStatus, string $storedStatus): void
    {
        $plan = $this->makeCarePlan();
        $employeeUuid = (string) Str::uuid();
        $approval = $this->localGrant($plan, $employeeUuid);
        $response = $this->approvalPage([$this->remoteGrant($plan, $employeeUuid, $approval->uuid, $remoteStatus)]);
        $this->mockApi()->shouldReceive('getPatientApprovals')->once()->andReturn($response);

        $this->syncCarePlanApprovals($plan);

        $this->assertSame($storedStatus, $approval->fresh()->status);
        $this->assertTrue($approval->fresh()->getAttribute('is_verified'));
        $this->assertFalse($plan->fresh()->hasGrantedApprovalForEmployeeUuid($employeeUuid));
    }

    public function test_empty_snapshot_revokes_only_the_grants_of_the_plan_and_preserves_pending_jobs(): void
    {
        $plan = $this->makeCarePlan();
        $employeeUuid = (string) Str::uuid();
        $stale = $this->localGrant($plan, $employeeUuid);
        $otherEmployee = $this->localGrant($plan, (string) Str::uuid());
        $otherPlan = $this->localGrant($this->makeCarePlan(), $employeeUuid);
        $pending = $this->localGrant($plan, $employeeUuid);
        $pending->update(['status' => 'pending', 'is_verified' => false]);
        Repository::approval()->attachEhealthLink($pending, ['href' => '/jobs/pending']);
        $this->mockApi()->shouldReceive('getPatientApprovals')->once()->andReturn($this->approvalPage([]));

        $this->syncCarePlanApprovals($plan);

        $this->assertSame('inactive', $stale->fresh()->status);
        $this->assertSame('inactive', $otherEmployee->fresh()->status);
        $this->assertSame('active', $otherPlan->fresh()->status);
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertFalse($plan->fresh()->hasGrantedApprovalForEmployeeUuid($employeeUuid));
    }

    public function test_all_pages_are_imported_before_reconciling_missing_grants(): void
    {
        $plan = $this->makeCarePlan();
        $employeeUuid = (string) Str::uuid();
        $first = $this->localGrant($plan, $employeeUuid);
        $second = $this->localGrant($plan, (string) Str::uuid());
        $stale = $this->localGrant($plan, (string) Str::uuid());
        $query = ['granted_resource_type' => 'care_plan', 'granted_resources' => $plan->uuid];
        $api = $this->mockApi();
        $api->shouldReceive('getPatientApprovals')->once()->with($plan->person->uuid, $query + ['page' => 1])
            ->andReturn($this->approvalPage([$this->remoteGrant($plan, $employeeUuid, $first->uuid)], 1, 2));
        $api->shouldReceive('getPatientApprovals')->once()->with($plan->person->uuid, $query + ['page' => 2])
            ->andReturn($this->approvalPage([$this->remoteGrant($plan, $second->grantedTo->value, $second->uuid)], 2, 2));

        $this->syncCarePlanApprovals($plan);

        $this->assertSame('active', $first->fresh()->status);
        $this->assertSame('active', $second->fresh()->status);
        $this->assertSame('inactive', $stale->fresh()->status);
    }

    public function test_a_failed_later_page_preserves_the_entire_local_snapshot(): void
    {
        $plan = $this->makeCarePlan();
        $employeeUuid = (string) Str::uuid();
        $approval = $this->localGrant($plan, $employeeUuid);
        $query = ['granted_resource_type' => 'care_plan', 'granted_resources' => $plan->uuid];
        $api = $this->mockApi();
        $api->shouldReceive('getPatientApprovals')->once()->with($plan->person->uuid, $query + ['page' => 1])
            ->andReturn($this->approvalPage([$this->remoteGrant($plan, $employeeUuid, $approval->uuid, 'terminated')], 1, 2));
        $api->shouldReceive('getPatientApprovals')->once()->with($plan->person->uuid, $query + ['page' => 2])
            ->andThrow(new \RuntimeException('Second page unavailable'));

        try {
            $this->syncCarePlanApprovals($plan);
            $this->fail('An incomplete snapshot must not be accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Second page unavailable', $exception->getMessage());
        }
        $this->assertSame('active', $approval->fresh()->status);
        $this->assertTrue($plan->fresh()->hasGrantedApprovalForEmployeeUuid($employeeUuid));
    }

    #[DataProvider('incompleteSnapshotPages')]
    public function test_malformed_page_preserves_the_stored_approvals(bool $failsOnSecondPage): void
    {
        $plan = $this->makeCarePlan();
        $approval = $this->localGrant($plan, (string) Str::uuid());
        $attributesBefore = $approval->fresh()->getAttributes();
        $pages = $failsOnSecondPage
            ? [$this->validatedPage(['data' => [], 'paging' => ['page_number' => 1, 'total_pages' => 2]]), $this->validatedPage([])]
            : [$this->validatedPage([])];
        $this->mockApi()->shouldReceive('getPatientApprovals')->times(count($pages))->andReturn(...$pages);

        try {
            $this->syncCarePlanApprovals($plan);
            $this->fail('A malformed page must not be accepted.');
        } catch (ValidationException) {
            $this->assertSame($attributesBefore, $approval->fresh()->getAttributes());
        }
    }

    public static function incompleteSnapshotPages(): array
    {
        return ['first page' => [false], 'later page' => [true]];
    }

    #[DataProvider('approvalPagingFields')]
    public function test_complete_empty_snapshot_reconciles_after_all_pages(string $pageField): void
    {
        $plan = $this->makeCarePlan();
        $approval = $this->localGrant($plan, (string) Str::uuid());
        $api = $this->mockApi();
        foreach ([1, 2] as $page) {
            $api->shouldReceive('getPatientApprovals')->once()
                ->with($plan->person->uuid, Mockery::on(static fn(array $query): bool => $query['page'] === $page))
                ->andReturnUsing(function () use ($approval, $pageField, $page): EHealthResponse {
                    $this->assertSame('active', $approval->fresh()->status);

                    return $this->validatedPage(['data' => [], 'paging' => [$pageField => $page, 'total_pages' => 2]]);
                });
        }

        $this->syncCarePlanApprovals($plan);

        $this->assertSame('inactive', $approval->fresh()->status);
    }

    public static function approvalPagingFields(): array
    {
        return ['runtime' => ['page_number'], 'documented' => ['page']];
    }

    public function test_expiration_is_stored_in_the_local_time(): void
    {
        $plan = $this->makeCarePlan();
        $employeeUuid = (string) Str::uuid();
        $approval = $this->localGrant($plan, $employeeUuid);
        $remote = ['expires_at' => '2027-01-10T12:00:00Z'] + $this->remoteGrant($plan, $employeeUuid, $approval->uuid);
        $this->mockApi()->shouldReceive('getPatientApprovals')->once()->andReturn($this->approvalPage([$remote]));

        $this->syncCarePlanApprovals($plan);

        $this->assertSame('2027-01-10 14:00:00', $approval->fresh()->expiresAt->toDateTimeString());
    }

    public function test_direct_sync_and_completed_jobs_cannot_restore_terminated_access(): void
    {
        $plan = $this->makeCarePlan();
        $employeeUuid = (string) Str::uuid();
        $approval = $this->localGrant($plan, $employeeUuid);
        $data = new ApprovalDetails($this->remoteGrant($plan, $employeeUuid, $approval->uuid, 'terminated'));
        Repository::approval()->sync($data, $plan, $approval);
        $this->assertSame('terminated', $approval->fresh()->status);
        $approval->update(['status' => 'active']);
        $link = Repository::approval()->attachEhealthLink($approval, ['href' => '/jobs/completed']);

        Repository::approval()->saveCreated($link, $data);

        $this->assertSame('terminated', $approval->fresh()->status);
        $this->assertFalse($plan->fresh()->hasGrantedApprovalForEmployeeUuid($employeeUuid));
    }

    private function localGrant(CarePlan $plan, string $employeeUuid): Approval
    {
        $identifier = Identifier::create(['value' => $employeeUuid]);

        return $plan->approvals()->create([
            'uuid' => (string) Str::uuid(), 'granted_to_id' => $identifier->id,
            'granted_to_type' => 'employee', 'status' => 'active', 'is_verified' => true,
            'access_level' => 'write', 'expires_at' => now()->addDay(),
        ]);
    }

    private function remoteGrant(CarePlan $plan, string $employeeUuid, string $uuid, string $status = 'active'): array
    {
        return [
            'id' => $uuid, 'status' => $status, 'is_verified' => true, 'access_level' => 'write',
            'expires_at' => now()->addDay()->toIso8601String(),
            'granted_to' => ['identifier' => ['value' => $employeeUuid, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'employee']]]]],
            'granted_resources' => [['identifier' => ['value' => $plan->uuid, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'care_plan']]]]]],
        ];
    }

    private function mockApi(): MockInterface
    {
        $api = $this->mock(ApprovalApi::class);
        $api->shouldReceive('withToken')->andReturnSelf();

        return $api;
    }

    private function validatedPage(array $body): EHealthResponse
    {
        return new EHealthResponse(
            new Response(200, [], json_encode((object) $body, JSON_THROW_ON_ERROR)),
            static fn(EHealthResponse $response): ApprovalGetMany => new ReflectionMethod(ApprovalApi::class, 'validateApprovalList')
                ->invoke(new ApprovalApi(), $response),
        );
    }

    private function approvalPage(array $data, int $page = 1, int $totalPages = 1): EHealthResponse
    {
        return new EHealthResponse(new Response(200, [], json_encode([
            'data' => $data, 'paging' => ['page_number' => $page, 'total_pages' => $totalPages],
        ], JSON_THROW_ON_ERROR)), static fn(EHealthResponse $response): ApprovalGetMany => new ApprovalGetMany($response->getData()));
    }

    private function makeCarePlan(): CarePlan
    {
        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);

        $party = Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Doctor',
            'last_name' => 'Who',
            'tax_id' => (string) random_int(1000000000, 9999999999),
            'birth_date' => '1970-01-01',
            'gender' => 'MALE',
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'doctor-'.Str::random(8).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Dr. Test',
            'employee_type' => \App\Enums\User\Role::DOCTOR->value,
            'status' => \App\Enums\Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $user->id,
            'party_id' => $party->id,
        ]);

        $person = Person::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'John',
            'last_name' => 'Doe',
            'birth_date' => '1990-01-01',
            'gender' => 'MALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        return CarePlan::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $person->id,
            'author_id' => $employee->id,
            'legal_entity_id' => $legalEntity->id,
            'period_start' => now()->format('Y-m-d'),
            'title' => 'Test Care Plan',
            'status' => 'draft',
        ]);
    }
}
