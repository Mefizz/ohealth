<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\ServiceRequest\EhealthComplete as EhealthCompleteData;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestProgramStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Enums\ResourceType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\ServiceRequest\Forms\ServiceRequestCompletionForm;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Completion of a service request with a medical record of the legal entity that provided the service.
 */
abstract class ServiceRequestCompletionComponent extends ServiceRequestComponent
{
    /**
     * Scope of the submissions that complete a service request.
     */
    protected const string COMPLETE_SCOPE = 'service_request:complete';

    public ServiceRequestCompletionForm $completionForm;

    public bool $showCompleteModal = false;

    /**
     * Completions eHealth has not confirmed yet, keyed by the eHealth ID of the service request.
     *
     * @var array<string, bool>
     */
    #[Locked]
    public array $pendingCompletions = [];

    /**
     * Types of the medical records the category of the service request can be completed with.
     *
     * @return list<string>
     */
    #[Computed]
    public function completionTypes(): array
    {
        $uuid = $this->completionForm->completingId;
        $record = $uuid === '' ? null : Repository::serviceRequest()->findByUuid($uuid);

        return $record !== null
            ? $record->completionTypes()
            : [
                ResourceType::ENCOUNTER->value,
                ResourceType::PROCEDURE->value,
                ResourceType::DIAGNOSTIC_REPORT->value,
            ];
    }

    /**
     * Medical records of the selected type the service request can be completed with.
     *
     * @return list<array{uuid: string, label: string}>
     */
    #[Computed]
    public function completionResources(): array
    {
        return $this->resourcesOfType($this->completionForm->resourceType);
    }

    /**
     * Clear the selected medical record once its type is changed.
     *
     * @return void
     */
    public function updatedCompletionFormResourceType(): void
    {
        $this->completionForm->resourceUuid = '';
    }

    /**
     * Open the modal for completing the service request with the first type that has a suitable medical record.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openCompleteModal(string $uuid): void
    {
        $serviceRequest = $this->findServiceRequest($uuid);

        if ($serviceRequest === null) {
            Session::flash('error', __('referrals.messages.not_found'));

            return;
        }

        if (!$this->canManageUsage($serviceRequest)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $patientUuid = data_get($serviceRequest, 'subject.identifier.value');

        if ($patientUuid === null) {
            Session::flash('error', __('referrals.messages.patient_identifier_missing'));

            return;
        }

        if (!Person::whereUuid($patientUuid)->exists()) {
            Session::flash('error', __('referrals.messages.patient_not_found'));

            return;
        }

        $this->completionForm->reset();
        $this->completionForm->resetValidation();
        $this->completionForm->completingId = $uuid;

        $types = $this->completionTypes;
        $typeWithResources = array_find(
            array_reverse($types),
            fn (string $type): bool => $this->resourcesOfType($type) !== [],
        );

        $this->completionForm->resourceType = $typeWithResources ?? $types[0];
        $this->showCompleteModal = true;
    }

    /**
     * Complete the service request with the medical record selected in the modal.
     *
     * @return void
     */
    public function confirmComplete(): void
    {
        $uuid = $this->completionForm->completingId;
        $serviceRequest = $this->findServiceRequest($uuid);

        if ($serviceRequest === null || !$this->canManageUsage($serviceRequest)) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->completionForm->validate();

        $requestData = objectMapper()->map($this->completionForm, EhealthCompleteData::class)->toArray();

        try {
            $response = $this->submit(
                $this->findDetailedRecord($uuid, data_get($serviceRequest, 'subject.identifier.value')),
                [
                    'status' => ServiceRequestStatus::COMPLETED->value,
                    'programProcessingStatus' => ServiceRequestProgramStatus::COMPLETED->value,
                ],
                static fn (): EHealthResponse => EHealth::serviceRequest()->complete($uuid, $requestData),
                self::COMPLETE_SCOPE,
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while completing a service request');

            return;
        } catch (Throwable $exception) {
            $this->handleOperationErrors($exception, 'Service request is not completed');

            return;
        }

        $this->showCompleteModal = false;

        if ($response === null) {
            $this->pendingCompletions[$uuid] = true;
            $this->updateServiceRequest($uuid, ['hasCompletion' => true]);

            Session::flash('info', __('care-plan.submission_pending'));

            return;
        }

        $this->updateServiceRequest($uuid, [
            'status' => ServiceRequestStatus::COMPLETED->value,
            'program_processing_status' => data_get($response, 'program_processing_status'),
        ]);

        Session::flash('success', __('referrals.messages.complete_success'));
    }

    /**
     * Show the completions finished by the queued job since the last check. Polled by the page, so eHealth is not asked.
     *
     * @return void
     */
    public function checkPendingCompletions(): void
    {
        foreach (array_keys($this->pendingCompletions) as $uuid) {
            $record = Repository::serviceRequest()->findByUuid($uuid);

            if ($record === null) {
                unset($this->pendingCompletions[$uuid]);

                continue;
            }

            $this->showCompletionResult($record, $record->latestSubmission(self::COMPLETE_SCOPE));
        }
    }

    /**
     * Ask eHealth for the result of the completion and show it.
     *
     * @param  string  $uuid
     * @return void
     */
    public function checkReferralCompletion(string $uuid): void
    {
        $serviceRequest = $this->findServiceRequest($uuid);
        $record = $serviceRequest === null ? null : Repository::serviceRequest()->findByUuid($uuid);

        if ($record === null || $record->person?->uuid !== data_get($serviceRequest, 'subject.identifier.value')) {
            unset($this->pendingCompletions[$uuid]);

            return;
        }

        $submission = $record->latestSubmission(self::COMPLETE_SCOPE);

        try {
            if ($submission?->status === JobStatus::PENDING->value && $submission->href) {
                $this->finishProcessedSubmission($submission);
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while checking the completion of a service request');

            return;
        } catch (Throwable $exception) {
            $this->handleOperationErrors($exception, 'Completion of a service request is not checked');

            return;
        }

        $this->showCompletionResult($record, $submission);
    }

    /**
     * Medical records of the given type the service request being completed was provided with. Only the finished ones of
     * the current legal entity are offered.
     *
     * @param  string  $type
     * @return list<array{uuid: string, label: string}>
     */
    protected function resourcesOfType(string $type): array
    {
        $uuid = $this->completionForm->completingId;
        $patientUuid = data_get($this->findServiceRequest($uuid), 'subject.identifier.value');
        $patient = $patientUuid === null ? null : Person::whereUuid($patientUuid)->first();

        if ($patient === null || !in_array($type, $this->completionTypes, true)) {
            return [];
        }

        return match (ResourceType::from($type)) {
            ResourceType::ENCOUNTER => Encounter::wherePersonId($patient->id)
                ->providedBy($uuid)
                ->with(['type.coding', 'class', 'period', 'episode'])
                ->latest('id')
                ->get()
                ->filter(static fn (Encounter $encounter): bool => $encounter->belongsToCurrentLegalEntity())
                ->map(fn (Encounter $encounter): array => [
                    'uuid' => $encounter->uuid,
                    'label' => $this->completionLabel($this->encounterName($encounter), $encounter->period?->start),
                ])
                ->values()
                ->all(),
            ResourceType::PROCEDURE => $this->describeResources(Procedure::wherePersonId($patient->id)->providedBy($uuid), $type),
            ResourceType::DIAGNOSTIC_REPORT => $this->describeResources(DiagnosticReport::wherePersonId($patient->id)->providedBy($uuid), $type),
        };
    }

    /**
     * Describe the procedures or diagnostic reports by their type and creation time.
     *
     * @param  Builder  $resources
     * @param  string  $type
     * @return list<array{uuid: string, label: string}>
     */
    protected function describeResources(Builder $resources, string $type): array
    {
        return $resources->latest('id')->get()
            ->map(fn (Procedure|DiagnosticReport $resource): array => [
                'uuid' => $resource->uuid,
                'label' => $this->completionLabel(__("care-plan.emz_type.$type"), $resource->created_at?->format('d.m.Y H:i')),
            ])
            ->all();
    }

    /**
     * Name of the encounter by its type or class.
     *
     * @param  Encounter  $encounter
     * @return string
     */
    protected function encounterName(Encounter $encounter): string
    {
        $dictionaries = dictionary()->basics()
            ->getMultipleFormatted(['eHealth/encounter_types', 'eHealth/encounter_classes'], onlyActive: false)
            ->toArray();

        return $dictionaries['eHealth/encounter_types'][$encounter->type?->coding->first()?->code ?? '']
            ?? ($dictionaries['eHealth/encounter_classes'][$encounter->class?->code ?? ''] ?? __('encounters.label'));
    }

    /**
     * Name of the medical record with its date when there is one.
     *
     * @param  string  $name
     * @param  string|null  $date
     * @return string
     */
    protected function completionLabel(string $name, ?string $date): string
    {
        return implode(' · ', array_filter([$name, $date]));
    }

    /**
     * Show the result of the completion, keep following it while eHealth has not processed it.
     *
     * @param  ServiceRequestRequest  $record
     * @param  EhealthLink|null  $submission  Null when the service request was not completed by the legal entity
     * @return void
     */
    protected function showCompletionResult(ServiceRequestRequest $record, ?EhealthLink $submission): void
    {
        if ($submission?->status === JobStatus::PENDING->value) {
            $this->pendingCompletions[$record->uuid] = true;

            return;
        }

        unset($this->pendingCompletions[$record->uuid]);

        if ($submission?->status === JobStatus::FAILED->value) {
            $this->showRejection($submission, 'eHealth rejected the completion of a service request');
            $this->updateServiceRequest($record->uuid, ['hasCompletion' => true]);

            return;
        }

        $record->refresh();

        $this->updateServiceRequest($record->uuid, [
            'status' => $record->status,
            'program_processing_status' => $record->programProcessingStatus,
        ]);

        if ($record->status === ServiceRequestStatus::COMPLETED->value) {
            Session::flash('success', __('referrals.messages.complete_success'));
        } else {
            Session::flash('warning', __('referrals.messages.action_unavailable'));
        }
    }
}
