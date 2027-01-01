<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EmployeeRequestsSyncAll extends EHealthJob
{
    use BatchLegalEntityQueries;

    public const string BATCH_NAME = 'EmployeeRequestsSyncAll';
    public const string SCOPE_REQUIRED = 'employee_request:read';
    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE_REQUEST;

    public function handle(): void
    {
        if ($this->batch()?->processedJobs === 0) {
            $this->sendEntityNotification(static::ENTITY, 'started');
        }

        parent::handle();
    }

    protected function sendRequest(string $token): PromiseInterface|EHealthResponse
    {
        Log::info('[EmployeeRequestsSyncAll] Sending request for page ' . $this->page);

        return EHealth::employeeRequest()
            ->withToken($token)
            ->getMany(['edrpou' => $this->legalEntity->edrpou], $this->page);
    }

    protected function processResponse(?EHealthResponse $response): void
    {
        Log::info('[EmployeeRequestsSyncAll] Processing page ' . $this->page);

        $this->syncRequestsPage($response?->validate() ?? []);
    }

    /**
     * Stores a validated page of Get Employee Requests: closes the rejected and expired requests, applies the latest
     * approved request of every employee and inserts the unknown requests.
     *
     * @param  array  $eHealthData  Validated eHealth employee requests.
     * @return void
     */
    protected function syncRequestsPage(array $eHealthData): void
    {
        $remoteRequests = collect($eHealthData)->keyBy('uuid');

        if ($remoteRequests->isEmpty()) {
            return;
        }

        $approvedRequests = Repository::employee()->updatePendingRequestStatuses($remoteRequests, $this->legalEntity);

        $remoteEmployees = $approvedRequests['apply']
            ->filter(fn (EmployeeRequest $request): bool => $request->needsEmployeeSearch($remoteRequests->get($request->uuid)))
            ->mapWithKeys(fn (EmployeeRequest $request): array => [
                $request->uuid => $this->approvedEmployee($request),
            ]);

        Repository::employee()->applyApprovedRequests($approvedRequests, $remoteRequests, $remoteEmployees);
        Repository::employee()->insertMissingRequests($remoteRequests, $this->legalEntity);
    }

    /**
     * Searches Get Employees with the batch access token by the tax ID of the request for its approved eHealth employee.
     *
     * @param  EmployeeRequest  $request  Request with its revision, employee and division.
     * @return array|null Validated eHealth employee; null when there is no single match or the search fails.
     */
    protected function approvedEmployee(EmployeeRequest $request): ?array
    {
        if (blank($request->revisionTaxId())) {
            return null;
        }

        try {
            $employees = EHealth::employee()
                ->withToken($this->token)
                ->getMany($request->approvedEmployeeFilters($this->legalEntity), withIdentity: true)
                ->validate();
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException|RuntimeException $e) {
            Log::error('[EmployeeRequestsSyncAll] Approved employee search failed.', [
                'employee_request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $request->pickApprovedEmployee($employees);
    }

    protected function getAdditionalMiddleware(): array
    {
        return [new RateLimited('ehealth-employee-request-get')];
    }

    /**
     * Get the next entity job to be scheduled after EmployeeRequestSync completes.
     *
     * If the job is standalone, returns a CompleteSync job for the current legal entity.
     * Otherwise, returns a chain of EmployeeRequestDetailsUpsert jobs for employee requests with PARTIAL sync status,
     * followed by EmployeeDetailsUpsert jobs that store is_active of the positions created from applied requests.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        $employeeDetails = $this->getEmployeeDetailsStartJob($this->legalEntity, $this->nextEntity) ?? $this->nextEntity;
        $nextEntity = $this->getEmployeeRequestDetailsStartJob($this->legalEntity, $employeeDetails) ?? $employeeDetails;

        return $this->standalone || !$nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $nextEntity;
    }
}
