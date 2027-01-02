<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\EHealthJob;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthMisTokenException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Models\User;
use App\Repositories\Repository;
use Carbon\Carbon;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class EmployeeRequestDetailsUpsert extends EHealthJob
{
    use Dispatchable;
    use SerializesModels;

    public const string BATCH_NAME = 'EmployeeRequestDetailsSync';

    public const string SCOPE_REQUIRED = 'employee_request:read';

    public const string ENTITY = LegalEntity::ENTITY_EMPLOYEE_REQUEST;

    protected const int RATE_LIMIT_DELAY = 3;

    public function __construct(
        public EmployeeRequest $employeeRequest,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);
    }

    /**
     * Get data from EHealth API
     *
     * @throws EHealthConnectionException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        return EHealth::employeeRequest()->withToken($token)->getDetails($this->employeeRequest->uuid);
    }

    /**
     * Applies the eHealth decision to a request sent from this system or stores a request imported from the list.
     *
     * @param  EHealthResponse|null  $response  Get Employee Request details.
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        $validatedData = $response->validate();

        Log::info('Processing EmployeeRequestDetailsUpsert for employee_request:' . $this->employeeRequest->id . ', LE:' . ($this->legalEntity->id ?? 'N/A'));

        $this->employeeRequest->load(['revision', 'employee', 'division']);

        if ($this->employeeRequest->isPendingEhealth() && $this->employeeRequest->revision !== null) {
            $this->applyDecision($validatedData);
        } else {
            $this->saveImportedRequest($response, $validatedData);
        }
    }

    /**
     * Applies the decision on a pending request. The employee of an APPROVED request is stored from Get Employee details.
     * A request without an eHealth employee or with a failed update stays PARTIAL and pending until the next sync.
     *
     * @param  array  $validatedData  Validated Get Employee Request details.
     * @return void
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function applyDecision(array $validatedData): void
    {
        $remoteEmployee = null;
        $employeeDetails = null;

        if ($validatedData['status'] === RequestStatus::APPROVED->value
            && $this->employeeRequest->revision->status !== RevisionStatus::OUTDATED) {
            $remoteEmployee = $this->remoteEmployee();
            $employeeDetails = $remoteEmployee === null ? null : $this->fetchEmployeeDetails($remoteEmployee['uuid']);
        }

        try {
            $outcome = Repository::employee()->applyRequestDecision(
                $this->employeeRequest,
                $validatedData,
                $remoteEmployee,
                $employeeDetails
            );

            Log::info('[EmployeeRequestDetailsUpsert] Decision processed', [
                'employee_request_id' => $this->employeeRequest->id,
                'outcome' => $outcome,
            ]);
        } catch (Throwable $err) {
            Log::error('[EmployeeRequestDetailsUpsert] Failed to apply the decision', [
                'employee_request_id' => $this->employeeRequest->id,
                'error' => $err->getMessage(),
            ]);
        }
    }

    /**
     * Stores the fields and the revision of a request imported from the list and links its employee.
     * An APPROVED request without a stored employee stays PARTIAL; its revision keeps the eHealth employee UUID
     * for EmployeeRepository::linkImportedRequests(). The other data of a stored revision is not replaced.
     *
     * @param  EHealthResponse  $response  Get Employee Request details.
     * @param  array  $validatedData  Validated data of this response.
     * @return void
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function saveImportedRequest(EHealthResponse $response, array $validatedData): void
    {
        $status = RequestStatus::from($validatedData['status']);
        $validatedData['inserted_at'] = $this->toLocalTime($validatedData['inserted_at']);

        $user = User::whereEmail($validatedData['email'])->first();

        $employeeUuid = $status === RequestStatus::APPROVED ? $this->employeeUuidByRequest() : null;
        $employee = $employeeUuid === null
            ? $this->employeeRequest->employee
            : Employee::whereUuid($employeeUuid)->whereLegalEntityId($this->legalEntity?->id)->first();

        $this->employeeRequest->fill([
            ...$response->map(
                $validatedData,
                $this->legalEntity,
                $user?->id,
                ($employee?->partyId ?? $user?->partyId) ?? $this->employeeRequest->partyId,
            ),
            'legal_entity_uuid' => $this->legalEntity?->uuid,
            'employee_id' => $employee?->id,
            'inserted_at' => $validatedData['inserted_at'],
            'sync_status' => $status === RequestStatus::APPROVED && $employee === null
                ? JobStatus::PARTIAL->value
                : JobStatus::COMPLETED->value,
        ]);

        if (in_array($status, [RequestStatus::APPROVED, RequestStatus::REJECTED, RequestStatus::EXPIRED], true)) {
            $this->employeeRequest->appliedAt = $this->toLocalTime($validatedData['updated_at']);
        }

        $this->employeeRequest->save();

        if ($this->employeeRequest->revision === null) {
            Repository::revision()->saveRevision($this->employeeRequest, [
                'data' => [
                    ...EHealth::employeeRequest()->mapRevisionData($response),
                    ...($employeeUuid === null ? [] : ['employee_uuid' => $employeeUuid]),
                ],
                'ehealth_response' => ['data' => $response->getData()],
                'status' => match ($status) {
                    RequestStatus::APPROVED => RevisionStatus::APPLIED,
                    RequestStatus::REJECTED, RequestStatus::EXPIRED => RevisionStatus::OUTDATED,
                    default => RevisionStatus::SENT,
                },
            ]);
        } elseif ($employeeUuid !== null && $employee === null) {
            $this->employeeRequest->revision->update([
                'data' => [...$this->employeeRequest->revision->data, 'employee_uuid' => $employeeUuid],
            ]);
        }
    }

    /**
     * Returns the eHealth employee of the approved request: the linked position, then the position returned
     * by Get Employee ID by Employee Request ID, then the only match of the tax ID search.
     *
     * @return array<string, mixed>|null Employee with its uuid.
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function remoteEmployee(): ?array
    {
        $employeeUuid = $this->employeeRequest->employee?->uuid ?? $this->employeeUuidByRequest();

        return $employeeUuid === null ? $this->fetchApprovedEmployee() : ['uuid' => $employeeUuid];
    }

    /**
     * Returns employee_id of the approved request from Get Employee ID by Employee Request ID with the MIS token.
     *
     * @return string|null Null when the lookup fails or eHealth returns no employee.
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function employeeUuidByRequest(): ?string
    {
        try {
            return EHealth::employeeRequest()
                ->getEmployeeIdWithMisToken($this->employeeRequest->uuid)
                ->validate()['employee_id'] ?? null;
        } catch (EHealthConnectionException|EHealthMisTokenException|EHealthValidationException|EHealthResponseException|RuntimeException|ValidationException $err) {
            $this->reportFailedLookup('Employee id lookup failed', $err);

            return null;
        }
    }

    /**
     * Searches Get Employees by the tax ID of the request for its approved employee.
     *
     * @return array<string, mixed>|null Validated eHealth employee; null when there is no single match or the search fails.
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function fetchApprovedEmployee(): ?array
    {
        if (blank($this->employeeRequest->revisionTaxId())) {
            return null;
        }

        try {
            $employees = EHealth::employee()
                ->withToken($this->token)
                ->getMany($this->employeeRequest->approvedEmployeeFilters($this->legalEntity), withIdentity: true)
                ->validate();
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|RuntimeException|ValidationException $err) {
            $this->reportFailedLookup('Approved employee search failed', $err);

            return null;
        }

        return $this->employeeRequest->pickApprovedEmployee($employees);
    }

    /**
     * Returns validated Get Employee details grouped by entities.
     *
     * @param  string  $employeeUuid
     * @return array<string, mixed>|null Null when the details are unavailable, for example without the employee:details scope.
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function fetchEmployeeDetails(string $employeeUuid): ?array
    {
        try {
            return EHealth::employee()
                ->withToken($this->token)
                ->getDetails($employeeUuid, groupByEntities: true)
                ->validate();
        } catch (EHealthConnectionException|EHealthValidationException|EHealthResponseException|ValidationException $err) {
            $this->reportFailedLookup('Employee details are unavailable, the revision is applied', $err);

            return null;
        }
    }

    /**
     * Logs a failed additional request to eHealth and rethrows a Cloudflare block.
     *
     * @param  string  $message
     * @param  Throwable  $err
     * @return void
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function reportFailedLookup(string $message, Throwable $err): void
    {
        if ($err instanceof EHealthResponseException && $err->isCloudflareBlock()) {
            throw $err;
        }

        Log::warning('[EmployeeRequestDetailsUpsert] ' . $message, [
            'employee_request_id' => $this->employeeRequest->id,
            'error' => $err->getMessage(),
        ]);
    }

    /**
     * Converts an eHealth timestamp to the application timezone.
     *
     * @param  string  $timestamp
     * @return string
     */
    protected function toLocalTime(string $timestamp): string
    {
        return Carbon::parse($timestamp)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /**
     * Get additional middleware configurations for the job.
     *
     * @return array Returns an array of middleware configurations to be applied to the job
     */
    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-employee-request-get'),
        ];
    }

    // Get next entity job if needed
    protected function getNextEntityJob(): ?EHealthJob
    {
        return $this->standalone || !$this->nextEntity
            ? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin)
            : $this->nextEntity;
    }
}
