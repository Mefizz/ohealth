<?php

declare(strict_types=1);

namespace App\Listeners\eHealth;

use App\Classes\eHealth\EHealth;
use App\Enums\Employee\RequestStatus;
use App\Enums\Status;
use App\Events\EHealthUserLogin;
use App\Models\Employee\Employee;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use BackedEnum;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * After #802/#803, EmployeeCreate skips pending edits on login (no EmployeeRequest API there).
 * Roles with employee_request:read still need a safe apply path after email confirmation:
 * Get Employee Request by ID via syncPendingRequest for this user's pending edits only.
 *
 * Contract (team-lead aligned):
 * - Never call EmployeeRequest APIs from EmployeeCreate.
 * - Apply only when remote status is APPROVED (handled inside syncPendingRequest).
 * - Only the latest pending edit per employee_id is synced; older ones are superseded after apply.
 * - Scoped to the current legal entity (same email must not pull another LE's revisions).
 * - Do not gate on applied_at: Owner/party submit may set it while status stays NEW.
 *
 * Queued (#842): eHealth HTTP must not block the login HTTP request (504 risk).
 * Runs after EmployeeCreate is registered; the job executes asynchronously on the sync queue.
 *
 * Gate uses $event->scopes (same login-resolved list as syncPermissions), not Spatie can()/Auth::shouldUse —
 * queue workers have no login HTTP context and must not depend on the default guard.
 */
class EmployeePendingEditApply implements ShouldQueue
{
    use InteractsWithQueue;

    private const string REQUIRED_SCOPE = 'employee_request:read';

    /**
     * Same queue as other eHealth login sync listeners.
     *
     * @var string|null
     */
    public $queue = 'sync';

    /**
     * Budget for a small number of getDetails / employee-list calls.
     */
    public int $timeout = 90;

    public int $tries = 2;

    public function handle(EHealthUserLogin $event): void
    {
        // Login already merged OAuth + LE role scopes into $event->scopes — no Auth/Spatie team needed.
        if (!in_array(self::REQUIRED_SCOPE, $event->scopes, true)) {
            return;
        }

        $user = $event->user;

        if (!$this->restoreBearerToken($event)) {
            Log::error('[EmployeePendingEditApply] Missing or invalid eHealth token on queued apply.', [
                'user_id' => $user->id,
                'legal_entity_id' => $event->legalEntity->id,
            ]);

            return;
        }

        $pendingEdits = EmployeeRequest::query()
            ->with(['revision', 'employee', 'party', 'division'])
            ->filterByLegalEntityId($event->legalEntity->id)
            ->where('email', $user->email)
            ->pendingEhealth()
            ->whereNotNull('employee_id')
            ->whereNotNull('uuid')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            // One sync per employee: the newest pending edit only.
            ->unique(fn (EmployeeRequest $request): int => (int) $request->employeeId)
            ->values();

        if ($pendingEdits->isEmpty()) {
            return;
        }

        foreach ($pendingEdits as $request) {
            try {
                $result = $this->syncPendingRequest($request, $event->legalEntity);

                if ($result['outcome'] === EmployeeRequest::SYNC_APPROVED) {
                    Repository::employee()->markOlderPendingEditsSuperseded($request);
                }
            } catch (Throwable $e) {
                // Do not fail the whole job if one request fails; remaining edits can retry on next login/sync.
                Log::error('[EmployeePendingEditApply] Sync failed for request.', [
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function failed(EHealthUserLogin $event, Throwable $exception): void
    {
        Log::error('[EmployeePendingEditApply] Queued listener failed.', [
            'user_id' => $event->user->id,
            'legal_entity_id' => $event->legalEntity->id,
            'error' => $exception->getMessage(),
        ]);
    }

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

        $request->loadMissing(['revision', 'employee', 'party', 'division']);

        if (!session()->get(config('ehealth.api.oauth.bearer_token'))) {
            return [
                'outcome' => EmployeeRequest::SYNC_FAILED,
                'message' => __('employees.sync.session_token_missing'),
            ];
        }

        $remoteData = EHealth::employeeRequest()
            ->getDetails($request->uuid)
            ->validate();

        $remoteStatus = $remoteData['status'] instanceof BackedEnum
            ? $remoteData['status']->value
            : $remoteData['status'];

        switch ($remoteStatus) {
            case 'REJECTED':
                Repository::employee()->outdateRequest($request, RequestStatus::REJECTED, $remoteData);

                return [
                    'outcome' => EmployeeRequest::SYNC_REJECTED,
                    'message' => __('employees.sync.employee_request_status_updated', ['status' => $remoteStatus]),
                ];

            case 'EXPIRED':
                Repository::employee()->outdateRequest($request, RequestStatus::EXPIRED, $remoteData);

                return [
                    'outcome' => EmployeeRequest::SYNC_EXPIRED,
                    'message' => __('employees.sync.employee_request_status_updated', ['status' => $remoteStatus]),
                ];

            case 'NEW':
            case 'SIGNED':
                return [
                    'outcome' => EmployeeRequest::SYNC_PENDING,
                    'message' => __('employees.sync.employee_request_still_pending'),
                ];

            case RequestStatus::APPROVED->value:
                break;

            default:
                return [
                    'outcome' => EmployeeRequest::SYNC_FAILED,
                    'message' => __('employees.sync.employee_request_status_updated', ['status' => (string) $remoteStatus]),
                ];
        }

        $taxId = data_get($request->revision?->data, 'party.tax_id');
        $remoteEmployee = null;
        $employeeUuid = null;

        if (filled($request->employeeId)) {
            $employeeUuid = Employee::whereKey($request->employeeId)->value('uuid');
        }

        if ($employeeUuid === null && is_string($taxId) && $taxId !== '') {
            $remoteEmployee = $this->approvedEmployee($request, $taxId, $legalEntity->uuid);
            $employeeUuid = is_string($remoteEmployee['uuid'] ?? null) ? $remoteEmployee['uuid'] : null;
        }

        if ($employeeUuid === null) {
            return [
                'outcome' => EmployeeRequest::SYNC_FAILED,
                'message' => __('employees.sync.no_employees_found'),
            ];
        }

        $applyPayload = array_merge($remoteData, $remoteEmployee ?? []);
        $applyPayload['employee_id'] = $employeeUuid;
        $applyPayload['status'] = $remoteEmployee['status'] ?? Status::APPROVED->value;
        $applyPayload['legal_entity_id'] ??= $legalEntity->uuid;
        $applyPayload['party_uuid'] = data_get($remoteEmployee, 'party.uuid');

        Repository::employee()->applyApprovedRequest($request, $applyPayload);

        return [
            'outcome' => EmployeeRequest::SYNC_APPROVED,
            'message' => __('employees.sync.employee_request_success'),
        ];
    }

    /**
     * Searches Get Employees for the APPROVED employees with the tax ID and selects the one matching the request.
     *
     * @param  EmployeeRequest  $request
     * @param  string  $taxId  Tax ID of the request party.
     * @param  string  $legalEntityUuid  eHealth UUID of the request legal entity.
     * @return array|null Validated eHealth employee with uuid and party.uuid; null when there is no single match or the search fails.
     */
    protected function approvedEmployee(EmployeeRequest $request, string $taxId, string $legalEntityUuid): ?array
    {
        Log::info("[EmployeePendingEditApply] Searching eHealth for Employee by TaxID: {$taxId}");

        try {
            $employeesList = EHealth::employee()
                ->getMany($request->approvedEmployeeFilters($taxId, $legalEntityUuid), withIdentity: true)
                ->validate();

            if (empty($employeesList)) {
                Log::warning("[EmployeePendingEditApply] No APPROVED employees found in eHealth for Tax ID: {$taxId}.");

                return null;
            }

            return $request->pickApprovedEmployee($employeesList);
        } catch (Throwable $e) {
            Log::error(
                '[EmployeePendingEditApply] Search failed: ' . $e->getMessage(),
                ['exception' => $e, 'tax_id' => $taxId]
            );

            return null;
        }
    }

    /**
     * Queue workers have no login session — restore the bearer token captured on EHealthUserLogin.
     */
    private function restoreBearerToken(EHealthUserLogin $event): bool
    {
        if ($event->token === '') {
            return filled(session()->get(config('ehealth.api.oauth.bearer_token')));
        }

        try {
            $plainToken = Crypt::decryptString($event->token);
        } catch (Throwable) {
            return false;
        }

        if ($plainToken === '') {
            return false;
        }

        session()->put(config('ehealth.api.oauth.bearer_token'), $plainToken);

        return true;
    }
}
