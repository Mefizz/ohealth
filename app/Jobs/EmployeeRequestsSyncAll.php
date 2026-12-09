<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Traits\BatchLegalEntityQueries;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Throwable;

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
     * Applies a validated page of Get Employee Requests: sets REJECTED and EXPIRED statuses, applies the latest
     * APPROVED request per employee, closes its older APPROVED requests and inserts the unknown requests.
     *
     * @param  array  $eHealthData  Validated eHealth employee requests, or one request.
     * @return void
     */
    protected function syncRequestsPage(array $eHealthData): void
    {
        if (!empty($eHealthData) && (isset($eHealthData['uuid']) || isset($eHealthData['id']))) {
            $eHealthData = [$eHealthData];
        }

        $eHealthRequests = collect($eHealthData)->keyBy('uuid');

        if ($eHealthRequests->isEmpty()) {
            return;
        }

        $partition = Repository::employee()->partitionLatestApprovedPerEmployee(
            Repository::employee()->updatePendingRequestStatuses($eHealthRequests, $this->legalEntity)
        );
        $supersededByEmployee = $partition['superseded']->groupBy('employeeId');

        foreach ($partition['apply'] as $localRequest) {
            try {
                $remoteRequestData = $eHealthRequests->get($localRequest->uuid);
                $supersededRequests = $supersededByEmployee->get($localRequest->employeeId, collect());

                Repository::employee()->applyLatestApprovedRequest(
                    $localRequest,
                    $remoteRequestData,
                    $this->remoteEmployeeForBatch($localRequest, $remoteRequestData),
                    $supersededRequests
                );
            } catch (Throwable $e) {
                Log::error(
                    "[EmployeeRequestsSyncAll] Failed to process request ID {$localRequest->id}: " . $e->getMessage(),
                    ['exception' => $e]
                );
            }
        }

        Repository::employee()->insertMissingRequests($eHealthData, $this->legalEntity);
    }

    /**
     * Finds the approved eHealth employee of a list request, which carries no employee ID.
     *
     * @param  EmployeeRequest  $request
     * @param  array  $remoteRequestData  Validated eHealth request from Get Employee Requests.
     * @return array|null Null when the request data has an employee ID or the revision has no tax ID.
     */
    protected function remoteEmployeeForBatch(EmployeeRequest $request, array $remoteRequestData): ?array
    {
        if (filled($remoteRequestData['employee_id'] ?? ($remoteRequestData['employee_uuid'] ?? null))) {
            return null;
        }

        $taxId = data_get($request->revision?->data, 'party.tax_id');

        return is_string($taxId) && $taxId !== ''
            ? $this->approvedEmployee($request, $taxId, $this->legalEntity->uuid)
            : null;
    }

    /**
     * Searches Get Employees with the batch access token for the APPROVED employees with the tax ID
     * and selects the one matching the request.
     *
     * @param  EmployeeRequest  $request
     * @param  string  $taxId  Tax ID of the request party.
     * @param  string  $legalEntityUuid  eHealth UUID of the request legal entity.
     * @return array|null Validated eHealth employee with uuid and party.uuid; null when there is no single match or the search fails.
     */
    protected function approvedEmployee(EmployeeRequest $request, string $taxId, string $legalEntityUuid): ?array
    {
        Log::info("[EmployeeRequestsSyncAll] Searching eHealth for Employee by TaxID: {$taxId}");

        try {
            $employeesList = EHealth::employee()
                ->withToken($this->token)
                ->getMany($request->approvedEmployeeFilters($taxId, $legalEntityUuid), withIdentity: true)
                ->validate();

            if (empty($employeesList)) {
                Log::warning("[EmployeeRequestsSyncAll] No APPROVED employees found in eHealth for Tax ID: {$taxId}.");

                return null;
            }

            return $request->pickApprovedEmployee($employeesList);
        } catch (Throwable $e) {
            Log::error(
                '[EmployeeRequestsSyncAll] Search failed: ' . $e->getMessage(),
                ['exception' => $e, 'tax_id' => $taxId]
            );

            return null;
        }
    }

    protected function getAdditionalMiddleware(): array
    {
        return [new RateLimited('ehealth-employee-request-get')];
    }

    /**
     * Get the next entity job to be scheduled after EmployeeRequestSync completes.
     *
     * If the job is standalone, returns a CompleteSync job for the current legal entity.
     * Otherwise, returns a chain of EmployeeRequestDetailsUpsert jobs for employee requests with PARTIAL sync status.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        $nextEntity = $this->getEmployeeRequestDetailsStartJob($this->legalEntity, $this->nextEntity) ?? $this->nextEntity;

        return $this->standalone || !$nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $nextEntity;
    }
}
