<?php

declare(strict_types=1);

namespace App\Livewire\EmployeeRequest;

use App\Exceptions\EHealth\EHealthConnectionException;
use Auth;
use App\Models\User;
use App\Enums\JobStatus;
use Illuminate\Bus\Batch;
use App\Models\LegalEntity;
use Livewire\WithPagination;
use App\Classes\eHealth\EHealth;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Crypt;
use App\Enums\Employee\RequestStatus;
use App\Jobs\EmployeeRequestsSyncAll;
use Illuminate\Support\Facades\Session;
use App\Traits\BatchLegalEntityQueries;
use App\Models\Employee\EmployeeRequest;
use App\Livewire\Employee\EmployeeComponent;
use App\Livewire\Employee\Concerns\DeletesEmployeeRequestDraft;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Notifications\EmployeeRequestSyncCompleted;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Notifications\SyncNotification;
use App\Repositories\Repository;
use App\Models\Employee\Employee;
use App\Enums\Status;
use BackedEnum;
use Throwable;

class EmployeeRequestIndex extends EmployeeComponent
{
    use WithPagination;
    use BatchLegalEntityQueries;
    use DeletesEmployeeRequestDraft;

    protected const string BATCH_NAME = 'EmployeeRequestsSyncAll';
    protected const string DEPENDENT_BATCH_NAME = 'EmployeeRequestDetailsSync';

    public string $search = '';
    public string $status = '';

    /**
     * Represents the current synchronization status for the component.
     *
     * @var string
     */
    public string $syncStatus = '';

    private LegalEntity $legalEntity;

    /**
     * Index ACL flags for the Blade view (authorization lives in EmployeeRequestPolicy).
     *
     * @return array{
     *     request_view: bool,
     *     request_write: bool,
     *     request_delete: bool,
     *     employee_view: bool,
     *     employee_write: bool,
     *     employee_deactivate: bool
     * }
     */
    #[Computed]
    public function indexPermissions(): array
    {
        $user = Auth::user();

        return [
            'request_view' => $user->can('viewAny', EmployeeRequest::class),
            'request_write' => $user->can('create', EmployeeRequest::class),
            'request_delete' => $user->can('create', EmployeeRequest::class),
            'employee_view' => false,
            'employee_write' => false,
            'employee_deactivate' => false,
        ];
    }

    #[Computed]
    public function isSync(): bool
    {
        return $this->isSyncProcessing();
    }

    /**
     * Get the synchronization status of the employee request.
     *
     * @return string The current sync status
     */
    protected function getSyncStatus(): string
    {
        return legalEntity()?->getEntityStatus(LegalEntity::ENTITY_EMPLOYEE_REQUEST) ?? '';
    }

    /**
     * Determine if a synchronization process is currently running.
     *
     * @return bool True if a sync process is actively processing, false otherwise.
     */
    protected function isSyncProcessing(): bool
    {
        // Set the sync status only for EmployeeRequest
        $this->syncStatus = $this->getSyncStatus();

        return legalEntity()?->isSyncBlocked(LegalEntity::ENTITY_EMPLOYEE_REQUEST) ?? false;
    }

    public function boot(): void
    {
        $this->legalEntity = legalEntity();

        // This will ensure that the 'isSync' computed property is not cached between requests
        unset($this->isSync);
    }

    public function mount(LegalEntity $legalEntity): void
    {
        $this->authorize('viewAny', EmployeeRequest::class);

        $this->legalEntity = $legalEntity;

        $this->loadDictionaries();

        $this->syncStatus = $this->getSyncStatus();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function syncOne(int $requestId): void
    {
        Log::info("[SyncOne] Started for Request ID: {$requestId}");

        $localRequest = EmployeeRequest::with(['revision', 'employee', 'party', 'division'])
            ->where('legal_entity_id', legalEntity()->id)
            ->find($requestId);

        if (!$localRequest) {
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_not_found'),
                'type' => 'error',
            ]);

            return;
        }

        if (Auth::user()->cannot('viewAny', EmployeeRequest::class)) {
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_forbidden'),
                'type' => 'error',
            ]);

            return;
        }

        if (!$localRequest->isPendingEhealth()) {
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_not_pending'),
                'type' => 'warning',
            ]);

            return;
        }

        try {
            $result = $this->syncPendingRequest($localRequest, legalEntity());

            $type = match ($result['outcome']) {
                EmployeeRequest::SYNC_APPROVED => 'success',
                EmployeeRequest::SYNC_PENDING,
                EmployeeRequest::SYNC_REJECTED,
                EmployeeRequest::SYNC_EXPIRED => 'info',
                default => 'error',
            };

            $this->dispatch('flashMessage', [
                'message' => $result['message'],
                'type' => $type,
            ]);

            unset($this->requests);
        } catch (\Exception $e) {
            Log::error('[SyncOne] ERROR: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            $this->dispatch('flashMessage', [
                'message' => __('employees.sync.employee_request_failed', ['error' => $e->getMessage()]),
                'type' => 'error',
            ]);
        }
    }

    /**
     * Mass synchronization.
     * Process 1st page synchronously, dispatch Job for the rest.
     */
    public function sync(): void
    {
        if (Auth::user()->cannot('viewAny', EmployeeRequest::class)) {
            session()->flash('error', __('У вас немає дозволу на синхронізацію заявок'));

            return;
        }

        if ($this->isSyncProcessing()) {
            Session::flash('error', __('forms.errors.sync_already_running'));

            return;
        }

        $user = Auth::user();
        $token = session()->get(config('ehealth.api.oauth.bearer_token'));

        // Try to resume previous sync if it was paused or failed
        if ($this->syncStatus === JobStatus::PAUSED->value || $this->syncStatus === JobStatus::FAILED->value) {

            if ($this->resumeSynchronization($user, $token)) {
                $user->notify(new SyncNotification('employee_request', 'resumed'));

                return;
            }

            // The failed batch could have been restarted by a concurrent request, so don't start a full sync over it
            if ($this->hasRunningBatch([self::BATCH_NAME, self::DEPENDENT_BATCH_NAME, 'Full Employee Requests Sync for LE: ' . legalEntity()->id])) {
                Session::flash('error', __('forms.errors.sync_already_running'));

                return;
            }
        }

        // Notify start
        $user->notify(new SyncNotification('employee_request', 'started'));

        $this->dispatch('flashMessage', [
            'message' => __('employees.sync.started'),
            'type' => 'success'
        ]);

        try {
            // 1. Synchronous request for Page 1
            $response = EHealth::employeeRequest()->getMany(['edrpou' => legalEntity()->edrpou]); // Page 1 is default
        } catch (EHealthConnectionException $e) {
            Log::error('Employee Request sync failed: No connection.', ['error' => $e->getMessage()]);
            $this->dispatch('flashMessage', ['message' => 'Немає зв\'язку з ЕСОЗ', 'type' => 'error']);

            return;
        } catch (EHealthResponseException $e) {
            Log::error('Employee Request sync failed: API error.', ['error' => $e->getMessage()]);
            $this->dispatch('flashMessage', ['message' => 'Помилка API ЕСОЗ: ' . $e->getMessage(), 'type' => 'error']);

            return;
        } catch (\Exception $e) {
            Log::error('Employee Request sync failed: Unexpected error.', ['error' => $e->getMessage()]);
            $this->dispatch('flashMessage', ['message' => 'Виникла помилка при ініціалізації синхронізації', 'type' => 'error']);

            return;
        }

        // 2. Process Page 1 immediately
        $validatedData = $response->validate();
        $this->syncRequestsPage($validatedData, legalEntity());
        // Store result for dispatched jobs
        $batch = null;

        // 3. Check if there are more pages
        if ($response->isNotLast()) {
            $batch = Bus::batch([
                new EmployeeRequestsSyncAll(
                    legalEntity: $this->legalEntity,
                    page: 2,
                    nextEntity: null
                ),
            ])
                ->withOption('legal_entity_id', $this->legalEntity->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_EMPLOYEE_REQUEST)
                ->catch(callback: function (Batch $batch, \Throwable $e) use ($user) {
                    $message = __('employees.sync.failed');
                    Log::error('EmployeeRequest sync batch failed.', ['batch_id' => $batch->id, 'exception' => $e]);
                    $user->notify(new EmployeeRequestSyncCompleted($message, 'error'));
                })
                ->onQueue('sync')
                ->name(self::BATCH_NAME)
                ->dispatch();
        } else {
            $batch = Bus::batch($this->getEmployeeRequestDetailsStartJob($this->legalEntity, null))
                ->withOption('legal_entity_id', $this->legalEntity->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_EMPLOYEE_REQUEST)
                ->catch(callback: function (Batch $batch, \Throwable $e) use ($user) {
                    $message = __('employees.sync.failed');
                    Log::error('Employee sync batch failed.', ['batch_id' => $batch->id, 'exception' => $e]);
                    $user->notify(new EmployeeRequestSyncCompleted($message, 'error'));
                })
                ->onQueue('sync')
                ->name(self::DEPENDENT_BATCH_NAME)
                ->dispatch();
        }

        if ($batch?->totalJobs > 0) {
            legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_REQUEST);

            $message = __('Сторінка 1 оброблена. Решта завантажується фоново.');

            // Force refresh of the table
            $this->resetPage();
        } else {
            $message = __('Немає нових заявок для синхронізації');
        }

        $this->dispatch('flashMessage', [
            'message' => $message,
            'type' => 'success'
        ]);
    }

    /**
     * Resume the synchronization process for a user with the provided token.
     *
     * This method handles the continuation of a previously initiated synchronization
     * operation for a specific user using an authentication or session token.
     *
     * @param  User  $user  The user instance for whom synchronization should be resumed
     * @param  string  $token  The authentication or session token used to resume the sync process
     * @return bool True if a failed batch was found and restarted
     */
    protected function resumeSynchronization(User $user, string $token): bool
    {
        $encryptedToken = Crypt::encryptString($token);

        // Define the daily sync batch name (created by EmployeeRequestsSyncAll listener)
        $dailySyncName = 'Full Employee Requests Sync for LE: ' . legalEntity()->id;

        // Find all the EmployeeRequests failed batches for this legal entity and retry them
        $failedBatches = $this->findFailedBatchesByLegalEntity(legalEntity()->id, 'ASC');

        foreach ($failedBatches as $batch) {
            if (\in_array($this->baseBatchName($batch->name), [self::BATCH_NAME, self::DEPENDENT_BATCH_NAME, $dailySyncName], true)) {
                Log::info('Resuming EmployeeRequest sync batch: ' . $batch->name . ' id: ' . $batch->id);

                if ($this->restartBatch(
                    $batch,
                    $user,
                    $encryptedToken,
                    legalEntity(),
                    fn () => legalEntity()?->setEntityStatus(JobStatus::PROCESSING, LegalEntity::ENTITY_EMPLOYEE_REQUEST)
                )) {
                    $this->dispatch('flashMessage', [
                        'message' => __('forms.success.sync_resumed'),
                        'type' => 'success'
                    ]);

                    return true;
                }
            }
        }

        return false;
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
     * Applies a validated page of Get Employee Requests: sets REJECTED and EXPIRED statuses, applies the latest
     * APPROVED request per employee, closes its older APPROVED requests and inserts the unknown requests.
     *
     * @param  array  $eHealthData  Validated eHealth employee requests, or one request.
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    protected function syncRequestsPage(array $eHealthData, LegalEntity $legalEntity): void
    {
        if (!empty($eHealthData) && (isset($eHealthData['uuid']) || isset($eHealthData['id']))) {
            $eHealthData = [$eHealthData];
        }

        $eHealthRequests = collect($eHealthData)->keyBy('uuid');

        if ($eHealthRequests->isEmpty()) {
            return;
        }

        $partition = Repository::employee()->partitionLatestApprovedPerEmployee(
            Repository::employee()->updatePendingRequestStatuses($eHealthRequests, $legalEntity)
        );
        $supersededByEmployee = $partition['superseded']->groupBy('employeeId');

        foreach ($partition['apply'] as $localRequest) {
            try {
                $remoteRequestData = $eHealthRequests->get($localRequest->uuid);
                $supersededRequests = $supersededByEmployee->get($localRequest->employeeId, collect());

                Repository::employee()->applyLatestApprovedRequest(
                    $localRequest,
                    $remoteRequestData,
                    $this->remoteEmployeeForBatch($localRequest, $remoteRequestData, $legalEntity),
                    $supersededRequests
                );
            } catch (Throwable $e) {
                Log::error(
                    "[EmployeeRequestIndex] Failed to process request ID {$localRequest->id}: " . $e->getMessage(),
                    ['exception' => $e]
                );
            }
        }

        Repository::employee()->insertMissingRequests($eHealthData, $legalEntity);
    }

    /**
     * Finds the approved eHealth employee of a list request, which carries no employee ID.
     *
     * @param  EmployeeRequest  $request
     * @param  array  $remoteRequestData  Validated eHealth request from Get Employee Requests.
     * @param  LegalEntity  $legalEntity
     * @return array|null Null when the request data has an employee ID or the revision has no tax ID.
     */
    protected function remoteEmployeeForBatch(EmployeeRequest $request, array $remoteRequestData, LegalEntity $legalEntity): ?array
    {
        if (filled($remoteRequestData['employee_id'] ?? ($remoteRequestData['employee_uuid'] ?? null))) {
            return null;
        }

        $taxId = data_get($request->revision?->data, 'party.tax_id');

        return is_string($taxId) && $taxId !== ''
            ? $this->approvedEmployee($request, $taxId, $legalEntity->uuid)
            : null;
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
        Log::info("[EmployeeRequestIndex] Searching eHealth for Employee by TaxID: {$taxId}");

        try {
            $employeesList = EHealth::employee()
                ->getMany($request->approvedEmployeeFilters($taxId, $legalEntityUuid), withIdentity: true)
                ->validate();

            if (empty($employeesList)) {
                Log::warning("[EmployeeRequestIndex] No APPROVED employees found in eHealth for Tax ID: {$taxId}.");

                return null;
            }

            return $request->pickApprovedEmployee($employeesList);
        } catch (Throwable $e) {
            Log::error(
                '[EmployeeRequestIndex] Search failed: ' . $e->getMessage(),
                ['exception' => $e, 'tax_id' => $taxId]
            );

            return null;
        }
    }

    /**
     * Fetches the paginated list of all requests.
     * English annotations used as requested.
     */
    #[Computed]
    public function requests(): LengthAwarePaginator
    {
        return EmployeeRequest::query()
            ->with(['party', 'division', 'revision'])
            ->where('legal_entity_id', legalEntity()->id)
            ->whereHas('revision')
            ->when($this->search, fn ($query) => $query->searchByFullName($this->search))
            ->when($this->status !== '', function ($query) {
                match ($this->status) {
                    RequestStatus::FILTER_DRAFT => $query->localDraft(),
                    RequestStatus::NEW->value => $query->pendingEhealth(),
                    default => $query->where('status', $this->status),
                };
            })
            ->orderByRaw('COALESCE(inserted_at, created_at) DESC')
            ->paginate(20);
    }

    public function render(): object
    {
        return view('livewire.employee-request.employee-request-index', [
            'requests' => $this->requests,
            'statuses' => RequestStatus::filterChoices(),
            'dictionaries' => $this->dictionaries,
        ]);
    }
}
