<?php

declare(strict_types=1);

namespace App\Listeners\eHealth;

use App\Classes\eHealth\EHealth;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Events\EHealthUserLogin;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\Employee\EmployeeRequest;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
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
     * Scope of Get Employee details. Without it the revision is applied.
     */
    protected const string DETAILS_SCOPE = 'employee:details';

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

    /**
     * Synchronizes the newest pending edit of every position of the user after login.
     * A failed edit is logged and waits for the next login or sync. A Cloudflare block stops the loop,
     * so the remaining edits send no requests to eHealth.
     *
     * @param  EHealthUserLogin  $event
     * @return void
     */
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

        $withDetails = in_array(self::DETAILS_SCOPE, $event->scopes, true);

        foreach ($pendingEdits as $request) {
            try {
                if ($this->syncPendingRequest($request, $event->legalEntity, $withDetails) === EmployeeRequest::SYNC_APPROVED) {
                    Repository::employee()->markOlderPendingEditsSuperseded($request);
                }
            } catch (Throwable $e) {
                if ($e instanceof EHealthResponseException && $e->isCloudflareBlock()) {
                    Log::error('[EmployeePendingEditApply] Cloudflare blocked eHealth, the remaining edits are skipped.', [
                        'request_id' => $request->id,
                        ...$e->responseLogContext(),
                    ]);

                    break;
                }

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
     * Synchronizes one pending edit with Get Employee Request by ID and applies it when eHealth approved it.
     * Get Employee details is not requested for an OUTDATED revision, because only its request status is updated.
     *
     * @param  EmployeeRequest  $request  Pending edit with its revision, employee and division.
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @param  bool  $withDetails  Whether the token allows Get Employee details.
     * @return string One of the EmployeeRequest::SYNC_* outcomes.
     * @throws EHealthResponseException When Cloudflare blocks the request.
     * @throws Throwable
     */
    protected function syncPendingRequest(EmployeeRequest $request, LegalEntity $legalEntity, bool $withDetails = false): string
    {
        $remoteData = EHealth::employeeRequest()->getDetails($request->uuid)->validate();
        $isApproved = $remoteData['status'] === RequestStatus::APPROVED->value;

        $remoteEmployee = $isApproved && blank($request->employee?->uuid)
            ? $this->fetchApprovedEmployee($request, $legalEntity)
            : null;

        $needsDetails = $isApproved && $withDetails
            && $request->revision?->status !== RevisionStatus::OUTDATED;

        $employeeUuid = $request->employee?->uuid ?? ($remoteEmployee['uuid'] ?? null);
        $employeeDetails = $needsDetails && filled($employeeUuid)
            ? $this->fetchEmployeeDetails($request, $employeeUuid)
            : null;

        return Repository::employee()->applyRequestDecision($request, $remoteData, $remoteEmployee, $employeeDetails);
    }

    /**
     * Returns validated Get Employee details of the approved employee grouped by entities.
     *
     * @param  EmployeeRequest  $request
     * @param  string  $employeeUuid
     * @return array<string, mixed>|null Null when the details are unavailable; the revision is applied then.
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    protected function fetchEmployeeDetails(EmployeeRequest $request, string $employeeUuid): ?array
    {
        try {
            return EHealth::employee()->getDetails($employeeUuid, groupByEntities: true)->validate();
        } catch (EHealthConnectionException|EHealthResponseException|EHealthValidationException|ValidationException $e) {
            $this->rethrowCloudflareBlock($e);

            Log::warning('[EmployeePendingEditApply] Employee details are unavailable.', [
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
     * @throws EHealthResponseException When Cloudflare blocks the request.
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
            $this->rethrowCloudflareBlock($e);

            Log::error('[EmployeePendingEditApply] Approved employee search failed.', [
                'employee_request_id' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $request->pickApprovedEmployee($employees);
    }

    /**
     * Rethrows a Cloudflare block so that handle() stops sending requests to eHealth.
     *
     * @param  Throwable  $e
     * @return void
     * @throws EHealthResponseException When Cloudflare blocks the request.
     */
    private function rethrowCloudflareBlock(Throwable $e): void
    {
        if ($e instanceof EHealthResponseException && $e->isCloudflareBlock()) {
            throw $e;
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
