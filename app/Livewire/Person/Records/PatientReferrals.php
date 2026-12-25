<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Classes\eHealth\EHealth as SubmissionApi;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Jobs\ServiceRequestSync;
use App\Models\Declaration;
use App\Models\User;
use App\Notifications\RemoteEHealthLinksNotification;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use App\Services\MedicalEvents\MedicalRequestOwnership;
use Illuminate\Contracts\View\View;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use App\Traits\BatchLegalEntityQueries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Livewire\WithFileUploads;
use App\Enums\JobStatus;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

class PatientReferrals extends BasePatientComponent
{
    use BatchLegalEntityQueries;
    use WithFileUploads;

    #[Locked]
    public ?string $syncBatchId = null;

    /**
     * Completions eHealth has not confirmed yet, keyed by the eHealth ID of the service request.
     *
     * @var array<string, bool>
     */
    #[Locked]
    public array $pendingCompletions = [];

    /** @var list<array<string, mixed>> */
    public array $referrals = [];

    public string $filterStatus = '';

    public string $filterStartedAtFrom = '';

    public string $filterStartedAtTo = '';

    public string $filterEndedAtFrom = '';

    public string $filterEndedAtTo = '';

    public ?string $expandedUuid = null;

    protected function initializeComponent(): void
    {
        $this->loadReferrals();
        $this->syncBatchId = $this->findRunningBatchesByLegalEntity(legalEntity()->id)
            ->firstWhere('name', ServiceRequestSync::BATCH_NAME.'_'.$this->uuid)?->id;
    }

    /**
     * Load the service and device requests of the patient that meet the filters.
     *
     * @return void
     */
    #[On('service-request-updated')]
    public function loadReferrals(): void
    {
        if ($this->personId === null) {
            $this->referrals = [];

            return;
        }

        $this->validate([
            'filterStartedAtFrom' => ['nullable', 'date_format:Y-m-d'],
            'filterStartedAtTo' => ['nullable', 'date_format:Y-m-d'],
            'filterEndedAtFrom' => ['nullable', 'date_format:Y-m-d'],
            'filterEndedAtTo' => ['nullable', 'date_format:Y-m-d'],
        ], attributes: [
            'filterStartedAtFrom' => __('forms.filter_period_start_range'),
            'filterStartedAtTo' => __('forms.filter_period_start_range'),
            'filterEndedAtFrom' => __('forms.filter_period_end_range'),
            'filterEndedAtTo' => __('forms.filter_period_end_range'),
        ]);

        $filters = [
            'status' => $this->filterStatus !== '' ? $this->filterStatus : null,
            'started_at_from' => $this->filterStartedAtFrom !== '' ? $this->filterStartedAtFrom : null,
            'started_at_to' => $this->filterStartedAtTo !== '' ? $this->filterStartedAtTo : null,
            'ended_at_from' => $this->filterEndedAtFrom !== '' ? $this->filterEndedAtFrom : null,
            'ended_at_to' => $this->filterEndedAtTo !== '' ? $this->filterEndedAtTo : null,
        ];

        $rows = array_merge(
            MedicalEventsRepository::serviceRequest()->searchByPersonId($this->personId, $filters),
            MedicalEventsRepository::deviceRequest()->searchByPersonId($this->personId, $filters),
        );

        usort(
            $rows,
            static function (array $left, array $right): int {
                $leftDate = (string) ($left['startedAt'] ?? '');
                $rightDate = (string) ($right['startedAt'] ?? '');

                return [$rightDate, (int) ($right['id'] ?? 0)] <=> [$leftDate, (int) ($left['id'] ?? 0)];
            }
        );

        $states = $rows === [] ? [] : MedicalEventsRepository::serviceRequest()->completionStates(array_column($rows, 'uuid'));
        $this->pendingCompletions = [];
        foreach ($rows as &$row) {
            $row['hasCompletion'] = isset($states[$row['uuid']]);
            if (($states[$row['uuid']] ?? null) === JobStatus::PENDING->value) {
                $this->pendingCompletions[$row['uuid']] = true;
            }
            $row['canComplete'] = $row['kind'] === 'service_request'
                && !isset($this->pendingCompletions[$row['uuid']])
                && ($row['canComplete'] ?? false);
        }
        unset($row);
        $this->referrals = $rows;
    }

    public function applyFilters(): void
    {
        $this->loadReferrals();
    }

    public function sync(): void
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.search'));

            return;
        }
        if ($this->personId === null) {
            return;
        }

        $token = Session::get(config('ehealth.api.oauth.bearer_token'));
        if (!is_string($token) || $token === '') {
            Session::flash('error', __('referrals.messages.sync_session_expired'));

            return;
        }
        $legalEntity = legalEntity();
        $name = ServiceRequestSync::BATCH_NAME.'_'.$this->uuid;
        $lock = Cache::lock('referral-sync:'.$legalEntity->id.':'.$this->uuid, 120);
        if (!$lock->get()) {
            Session::flash('info', __('referrals.messages.sync_running'));

            return;
        }
        try {
            $running = $this->findRunningBatchesByLegalEntity($legalEntity->id)->firstWhere('name', $name);
            if ($running !== null) {
                $this->syncBatchId = $running->id;
                Session::flash('info', __('referrals.messages.sync_running'));

                return;
            }
            $hasPatientAccess = Declaration::accessGrantedTo(Auth::user(), $this->patient(), $legalEntity)->exists()
                || Approval::accessGrantedTo(Auth::user(), $this->patient(), $legalEntity)->exists();
            // ABAC rule 2 requires the requesting organization in the query without full patient access.
            $query = ['page_size' => 100];
            if (!$hasPatientAccess) {
                $query['requester_legal_entity'] = $legalEntity->uuid;
            }
            $response = SubmissionApi::serviceRequest()->withToken($token)->getBySearchParams($this->uuid, $query + ['status' => 'active', 'page' => 1]);
            $jobs = ServiceRequestSync::pageJobs($response, 1, 'active');
            foreach (['completed', 'entered_in_error', 'recalled'] as $status) {
                $jobs[] = new ServiceRequestSync(status: $status);
            }
            $connection = (string) config('queue.default');
            if (config('queue.connections.'.$connection.'.driver') === 'sync') {
                $connection = 'database';
            }
            $userId = Auth::id();
            $this->syncBatchId = Bus::batch($jobs)->name($name)
                ->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('patient_uuid', $this->uuid)
                ->withOption('person_id', $this->personId)
                ->withOption('query', $query)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', Auth::user())
                ->then(static function (Batch $batch) use ($userId): void {
                    $denied = (int) Cache::get('referral-sync-denied:'.$batch->id, 0);
                    User::find($userId)?->notify(new RemoteEHealthLinksNotification(
                        __($denied > 0 ? 'referrals.messages.sync_partial_access' : 'referrals.messages.sync_success', ['count' => $denied]),
                        $denied > 0 ? 'warning' : 'success'
                    ));
                })
                ->catch(static function (Batch $batch, Throwable $exception) use ($userId): void {
                    $error = match ($exception->getCode()) {
                        401 => 'sync_session_expired',
                        403 => 'sync_access_denied',
                        default => 'sync_failed',
                    };
                    Cache::put('referral-sync-error:'.$batch->id, $error, now()->addDay());
                    Log::warning('Patient referral synchronization batch failed', ['batchId' => $batch->id, 'exceptionType' => $exception::class]);
                    User::find($userId)?->notify(new RemoteEHealthLinksNotification(__('referrals.messages.'.$error), 'error'));
                })
                ->onConnection($connection)->onQueue('sync')->dispatch()->id;
            Session::flash('info', __($hasPatientAccess ? 'referrals.messages.sync_started' : 'referrals.messages.sync_started_own'));
        } catch (EHealthResponseException $exception) {
            Session::flash('error', __('referrals.messages.'.match ($exception->getCode()) {
                401 => 'sync_session_expired',
                403 => 'sync_access_denied',
                default => 'sync_failed',
            }));
        } catch (EHealthValidationException $exception) {
            Session::flash('error', $exception->getFormattedMessage());
        } catch (Throwable $exception) {
            Log::warning('Patient referral synchronization failed', ['exceptionType' => $exception::class]);
            Session::flash('error', __('referrals.messages.sync_failed'));
        } finally {
            $lock->release();
        }
        $this->loadReferrals();
    }

    public function checkSyncStatus(): void
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            $this->syncBatchId = null;
            Session::flash('error', __('service-requests.policy.search'));

            return;
        }
        if ($this->syncBatchId === null) {
            return;
        }
        $batch = Bus::findBatch($this->syncBatchId);
        if ($batch !== null && !$batch->finished() && !$batch->cancelled()) {
            $this->loadReferrals();

            return;
        }
        $error = Cache::get('referral-sync-error:'.$this->syncBatchId, 'sync_failed');
        $denied = (int) Cache::get('referral-sync-denied:'.$this->syncBatchId, 0);
        $this->syncBatchId = null;
        $this->loadReferrals();
        if ($batch === null || $batch->hasFailures() || $batch->cancelled()) {
            Session::flash('error', __('referrals.messages.'.$error));
        } elseif ($denied > 0) {
            Session::flash('warning', __('referrals.messages.sync_partial_access', ['count' => $denied]));
        } else {
            Session::flash('success', __('referrals.messages.sync_success'));
        }
    }

    public function resetFilters(): void
    {
        $this->reset([
            'filterStatus',
            'filterStartedAtFrom',
            'filterStartedAtTo',
            'filterEndedAtFrom',
            'filterEndedAtTo',
        ]);
        $this->resetValidation();
        $this->loadReferrals();
    }

    public function toggleDetails(string $uuid): void
    {
        $this->expandedUuid = $this->expandedUuid === $uuid ? null : $uuid;
    }

    /**
     * Open the page that signs the electronic prescription of a medical device.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openDeviceRequestSigning(string $uuid): void
    {
        abort_unless($this->personId !== null, 404);

        $record = app(MedicalRequestOwnership::class)->deviceForPerson($uuid, $this->personId);

        $this->redirectRoute('persons.device-requests.create', ['legalEntity' => legalEntity(), 'person' => $this->patient(), 'draft' => $record->uuid]);
    }

    /**
     * Prepare the memo about the electronic prescription of a medical device.
     *
     * @param  string  $uuid
     * @return string  Empty when the memo is not prepared
     */
    public function loadDeviceRequestMemo(string $uuid): string
    {
        $deviceRequests = app(DeviceRequestLifecycleService::class);

        try {
            $record = app(MedicalRequestOwnership::class)->deviceForPerson($uuid, $this->personId);
            $deviceRequests->authorizeAction(legalEntity(), 'device_request:read');

            return $deviceRequests->printoutHtml($this->patient(), $record->uuid);
        } catch (Throwable $exception) {
            Log::error('PatientReferrals: failed to load printout: '.$exception->getMessage());
            Session::flash('error', __('referrals.messages.memo_failed'));

            return '';
        }
    }

    public function render(): View
    {
        return view('livewire.person.records.referrals');
    }
}
