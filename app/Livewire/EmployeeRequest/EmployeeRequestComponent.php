<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRequest;

use App\Classes\eHealth\EHealth;
use App\Enums\Employee\RequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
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
            ? $this->approvedEmployee($request, $legalEntity)
            : null;

        $outcome = Repository::employee()->applyRequestDecision($request, $remoteData, $remoteEmployee);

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
     * Stores a validated page of Get Employee Requests: closes the rejected and expired requests, applies the latest
     * approved request of every employee and inserts the unknown requests.
     *
     * @param  array  $eHealthData  Validated eHealth employee requests.
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    protected function syncRequestsPage(array $eHealthData, LegalEntity $legalEntity): void
    {
        $remoteRequests = collect($eHealthData)->keyBy('uuid');

        if ($remoteRequests->isEmpty()) {
            return;
        }

        $approvedRequests = Repository::employee()->updatePendingRequestStatuses($remoteRequests, $legalEntity);

        $remoteEmployees = $approvedRequests['apply']
            ->filter(fn (EmployeeRequest $request): bool => $request->needsEmployeeSearch($remoteRequests->get($request->uuid)))
            ->mapWithKeys(fn (EmployeeRequest $request): array => [
                $request->uuid => $this->approvedEmployee($request, $legalEntity),
            ]);

        Repository::employee()->applyApprovedRequests($approvedRequests, $remoteRequests, $remoteEmployees);
        Repository::employee()->insertMissingRequests($remoteRequests, $legalEntity);
    }

    /**
     * Searches Get Employees by the tax ID of the request for its approved eHealth employee.
     *
     * @param  EmployeeRequest  $request  Request with its revision, employee and division.
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @return array|null Validated eHealth employee; null when there is no single match or the search fails.
     */
    protected function approvedEmployee(EmployeeRequest $request, LegalEntity $legalEntity): ?array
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
