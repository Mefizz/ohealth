<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\EHealth;
use App\Dto\ServiceRequest\RegistryRow;
use App\Enums\JobStatus;
use App\Enums\Person\EncounterStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Service request the encounter was provided by: its details, completion and the eHealth job of the completion.
 */
class EncounterServiceRequest extends ServiceRequestComponent
{
    #[Locked]
    public int $personId;

    #[Locked]
    public int $encounterId;

    public bool $showJobModal = false;

    /**
     * eHealth job of the completion shown in the modal.
     *
     * @var array{id?: string, status?: string, error?: string|null, refreshError?: string|null}
     */
    #[Locked]
    public array $completionJob = [];

    /**
     * Set the encounter and offer to complete its service request.
     *
     * @param  int  $personId
     * @param  int  $encounterId
     * @return void
     */
    public function mount(int $personId, int $encounterId): void
    {
        $this->personId = $personId;
        $this->encounterId = $encounterId;

        $this->promptCompletion();
    }

    /**
     * Details of the service request, null when it is not stored.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function serviceRequest(): ?array
    {
        $encounter = $this->encounter();
        $record = $this->record($encounter);

        if ($record === null) {
            return null;
        }

        $submission = $record->latestSubmission(self::COMPLETE_SCOPE);

        return [
            ...(array) objectMapper()->map($record, RegistryRow::class),
            'doctorName' => $record->requesterName(),
            'createdLabel' => $record->authoredOn !== null
                ? CarbonImmutable::parse($record->authoredOn, 'UTC')
                    ->setTimezone(config('app.timezone'))
                    ->format('d.m.Y H:i')
                : ($record->createdAt?->format('d.m.Y H:i') ?? '—'),
            'canComplete' => $encounter->status === EncounterStatus::FINISHED
                && $this->canManageUsage($this->toServiceRequest($record)),
            'hasCompletion' => $submission !== null,
            'submissionPending' => $submission?->status === JobStatus::PENDING->value,
        ];
    }

    /**
     * Offer to complete the service request once eHealth accepted the encounter, or follow the completion sent before.
     *
     * @return void
     */
    #[On('submission-processed')]
    public function promptCompletion(): void
    {
        unset($this->serviceRequest);

        $serviceRequest = $this->serviceRequest;

        if ($serviceRequest === null) {
            return;
        }

        if ($serviceRequest['submissionPending']) {
            $this->pendingCompletions[$serviceRequest['uuid']] = true;

            return;
        }

        if ($serviceRequest['canComplete'] && Auth::user()->can('complete', ServiceRequestRequest::class)) {
            $this->openCompleteModal($serviceRequest['uuid']);
        }
    }

    /**
     * Show the eHealth job of the completion, asking eHealth for its status while it is not processed.
     *
     * @return void
     */
    public function openJobModal(): void
    {
        if (Auth::user()->cannot('complete', ServiceRequestRequest::class)) {
            Session::flash('error', __('referrals.messages.complete_forbidden'));

            return;
        }

        $record = $this->record($this->encounter());
        $submission = $record?->latestSubmission(self::COMPLETE_SCOPE);

        if ($submission === null) {
            Session::flash('info', __('referrals.messages.completion_job_missing'));

            return;
        }

        $refreshError = null;

        try {
            if ($submission->status === JobStatus::PENDING->value && $submission->href) {
                $this->finishProcessedSubmission($submission);
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $refreshError = __('referrals.messages.completion_job_refresh_failed');
            $exception->handle('Error when getting the completion job of a service request');
        } catch (Throwable $exception) {
            $refreshError = __('referrals.messages.completion_job_refresh_failed');
            $this->handleOperationErrors($exception, 'Completion job of a service request is not checked', $refreshError);
        }

        $job = $submission->job?->response_data ?? [];

        $this->completionJob = [
            'id' => $submission->href ? basename($submission->href) : '—',
            'status' => JobStatus::tryFrom($submission->status)?->label() ?? $submission->status,
            'error' => isset($job['error']) ? EHealth::job()->jobError($job)->getFormattedMessage() : null,
            'refreshError' => $refreshError,
        ];

        if ($submission->status === JobStatus::PENDING->value) {
            $this->pendingCompletions[$record->uuid] = true;
        } else {
            unset($this->pendingCompletions[$record->uuid]);
        }

        unset($this->serviceRequest);

        $this->showJobModal = true;
    }

    /**
     * Render the service request of the encounter.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request.encounter-service-request');
    }

    /**
     * {@inheritDoc}
     */
    protected function findServiceRequest(string $uuid): ?array
    {
        $encounter = $this->encounter();
        $record = $this->record($encounter);

        return $encounter->status === EncounterStatus::FINISHED && $record?->uuid === $uuid
            ? $this->toServiceRequest($record)
            : null;
    }

    /**
     * {@inheritDoc}
     */
    protected function updateServiceRequest(string $uuid, array $changes): void
    {
        unset($this->serviceRequest);
    }

    /**
     * Get the encounter of the patient.
     *
     * @return Encounter
     */
    protected function encounter(): Encounter
    {
        return Repository::encounter()->findForStandaloneDocument(
            $this->encounterId,
            Person::findOrFail($this->personId),
        );
    }

    /**
     * Stored service request the encounter was provided by.
     *
     * @param  Encounter  $encounter
     * @return ServiceRequestRequest|null
     */
    protected function record(Encounter $encounter): ?ServiceRequestRequest
    {
        return ServiceRequestRequest::incomingFor($encounter)
            ->withRegistryDetails()
            ->with(['requesterEmployee', 'employee.party', 'person'])
            ->first();
    }
}
