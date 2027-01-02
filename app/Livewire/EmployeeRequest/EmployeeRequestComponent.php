<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRequest;

use App\Classes\eHealth\EHealth;
use App\Enums\Employee\RequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthMisTokenException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Livewire\Employee\EmployeeComponent;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

abstract class EmployeeRequestComponent extends EmployeeComponent
{
    /**
     * Synchronizes one pending local request with Get Employee Request by ID and applies it when eHealth approved it.
     *
     * @param  EmployeeRequest  $request  Pending local request with an eHealth UUID.
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @return array{outcome: string, message: string} Outcome is one of the EmployeeRequest::SYNC_* constants.
     * @throws Throwable
     */
    protected function syncPendingRequest(EmployeeRequest $request, LegalEntity $legalEntity): array
    {
        if (!$request->isPendingEhealth() || !$request->uuid) {
            return [
                'outcome' => EmployeeRequest::SYNC_FAILED,
                'message' => __('employees.sync.employee_request_not_pending'),
            ];
        }

        if (!session()->get(config('ehealth.api.oauth.bearer_token'))) {
            return [
                'outcome' => EmployeeRequest::SYNC_FAILED,
                'message' => __('employees.sync.session_token_missing'),
            ];
        }

        $request->loadMissing(['revision', 'employee', 'party', 'division']);

        $remoteData = EHealth::employeeRequest()->getDetails($request->uuid)->validate();

        $remoteEmployee = $remoteData['status'] === RequestStatus::APPROVED->value && blank($request->employee?->uuid)
            ? $this->remoteEmployee($request, $legalEntity)
            : null;
        $employeeDetails = $remoteEmployee === null ? null : $this->fetchEmployeeDetails($request, $remoteEmployee['uuid']);

        $outcome = Repository::employee()->applyRequestDecision($request, $remoteData, $remoteEmployee, $employeeDetails);

        return [
            'outcome' => $outcome,
            'message' => match ($outcome) {
                EmployeeRequest::SYNC_APPROVED => __('employees.sync.employee_request_success'),
                EmployeeRequest::SYNC_PENDING => __('employees.sync.employee_request_still_pending'),
                EmployeeRequest::SYNC_EMPLOYEE_NOT_FOUND => __('employees.sync.no_employees_found'),
                default => __('employees.sync.employee_request_status_updated', ['status' => $remoteData['status']]),
            },
        ];
    }

    /**
     * Returns the eHealth employee of an approved request without a local position: the position returned
     * by Get Employee ID by Employee Request ID, then the only match of the tax ID search.
     *
     * @param  EmployeeRequest  $request  Request with its revision, employee and division.
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @return array<string, mixed>|null Employee with its uuid.
     */
    protected function remoteEmployee(EmployeeRequest $request, LegalEntity $legalEntity): ?array
    {
        $employeeUuid = $this->employeeUuidByRequest($request);

        return $employeeUuid === null ? $this->fetchApprovedEmployee($request, $legalEntity) : ['uuid' => $employeeUuid];
    }

    /**
     * Returns employee_id of the approved request from Get Employee ID by Employee Request ID with the MIS token.
     *
     * @param  EmployeeRequest  $request
     * @return string|null Null when the lookup fails or eHealth returns no employee.
     */
    protected function employeeUuidByRequest(EmployeeRequest $request): ?string
    {
        try {
            return EHealth::employeeRequest()->getEmployeeIdWithMisToken($request->uuid)->validate()['employee_id'] ?? null;
        } catch (EHealthConnectionException|EHealthMisTokenException|EHealthResponseException|EHealthValidationException|ValidationException|RuntimeException $e) {
            Log::warning('[EmployeeRequestComponent] Employee id lookup failed.', [
                'employee_request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Returns validated Get Employee details of the approved employee grouped by entities.
     *
     * @param  EmployeeRequest  $request
     * @param  string  $employeeUuid
     * @return array<string, mixed>|null Null when the details are unavailable; the revision is applied then.
     */
    protected function fetchEmployeeDetails(EmployeeRequest $request, string $employeeUuid): ?array
    {
        try {
            return EHealth::employee()->getDetails($employeeUuid, groupByEntities: true)->validate();
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException $e) {
            Log::warning('[EmployeeRequestComponent] Employee details are unavailable.', [
                'employee_request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Searches Get Employees by the tax ID of the request for its approved eHealth employee.
     *
     * @param  EmployeeRequest  $request  Request with its revision, employee and division.
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @return array|null Validated eHealth employee; null when there is no single match or the search fails.
     */
    protected function fetchApprovedEmployee(EmployeeRequest $request, LegalEntity $legalEntity): ?array
    {
        if (blank($request->revisionTaxId())) {
            return null;
        }

        try {
            $employees = EHealth::employee()
                ->getMany($request->approvedEmployeeFilters($legalEntity), withIdentity: true)
                ->validate();
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException|RuntimeException $e) {
            Log::error('[EmployeeRequestComponent] Approved employee search failed.', [
                'employee_request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $request->pickApprovedEmployee($employees);
    }
}
