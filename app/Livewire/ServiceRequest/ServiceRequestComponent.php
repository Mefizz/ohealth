<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Dto\ServiceRequest\EhealthUse as EhealthUseData;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestProgramStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Component;
use Throwable;

/**
 * Service request of a patient the legal entity provides the service of: taking it into work and following the
 * submissions of its changes to eHealth.
 */
abstract class ServiceRequestComponent extends Component
{
    /**
     * Find the service request shown on the page.
     *
     * @param  string  $uuid
     * @return array<string, mixed>|null  Null when the page does not show the service request
     */
    abstract protected function findServiceRequest(string $uuid): ?array;

    /**
     * Change the service request shown on the page.
     *
     * @param  string  $uuid
     * @param  array<string, mixed>  $changes
     * @return void
     */
    abstract protected function updateServiceRequest(string $uuid, array $changes): void;

    /**
     * Whether the service request can be taken into work.
     *
     * @param  array<string, mixed>  $serviceRequest
     * @return bool
     */
    public function canTakeIntoWork(array $serviceRequest): bool
    {
        return in_array($serviceRequest['status'] ?? '', ['active', 'new'], true)
            && !$this->canManageUsage($serviceRequest);
    }

    /**
     * Whether the service request is in work, so it can be completed or released.
     *
     * @param  array<string, mixed>  $serviceRequest
     * @return bool
     */
    public function canManageUsage(array $serviceRequest): bool
    {
        $status = $serviceRequest['status'] ?? '';

        if (in_array($status, ['draft', 'completed', 'recalled', 'revoked', 'entered_in_error', 'entered-in-error'], true)) {
            return false;
        }

        return in_array($status, ['in_progress', 'in_queue'], true)
            || ($serviceRequest['program_processing_status'] ?? '') === ServiceRequestProgramStatus::IN_PROGRESS->value;
    }

    /**
     * Reserve the service request for the legal entity, checking its medical program first. The one the legal entity has
     * already reserved is only updated locally.
     *
     * @param  string  $uuid
     * @param  string  $patientUuid
     * @return bool  False when the service request is refused or eHealth has not confirmed the request yet
     */
    protected function takeIntoWork(string $uuid, string $patientUuid): bool
    {
        $employee = Auth::user()->employees()->whereLegalEntityId(legalEntity()->id)->first();

        if ($employee === null) {
            Session::flash('error', __('care-plan.referral_api_no_active_employee'));

            return false;
        }

        try {
            $record = $this->findRecord($uuid, $patientUuid);
            $details = $this->fetchDetails($uuid, $patientUuid);

            if (!$this->isAvailableForUse($details)) {
                Session::flash('error', __('referrals.messages.action_unavailable'));

                return false;
            }

            $programUuid = data_get($details, 'program.identifier.value') ?? ($record?->programId ?: null);
            $isUsedByLegalEntity = $this->isUsedByLegalEntity($details);
            $requestData = objectMapper()->map($employee, EhealthUseData::class)->withProgram($programUuid)->toArray();

            if (!$isUsedByLegalEntity && $programUuid !== null && !$this->isProgramQualified($uuid, $requestData['program'])) {
                return false;
            }

            if ($isUsedByLegalEntity || $record?->detailsSyncedAt === null) {
                $record = $this->storeDetails($details, $record, $patientUuid);
            }

            if ($isUsedByLegalEntity) {
                if ($record !== null) {
                    Repository::serviceRequest()->saveStatus($record, ServiceRequestStatus::IN_PROGRESS->value);
                }

                $response = $details;
            } else {
                $response = $this->submit(
                    $record,
                    [
                        'status' => $details->get('status'),
                        'programProcessingStatus' => ServiceRequestProgramStatus::IN_PROGRESS->value,
                        ...Arr::toCamelCase($requestData),
                    ],
                    static fn (): EHealthResponse => EHealth::serviceRequest()->process($uuid, $requestData),
                    'service_request:use',
                    ['localStatus' => ServiceRequestStatus::IN_PROGRESS->value],
                );
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while taking a service request into work');

            return false;
        } catch (Throwable $exception) {
            $this->handleOperationErrors($exception, 'Service request is not taken into work');

            return false;
        }

        if ($response === null) {
            Session::flash('info', __('care-plan.submission_pending'));

            return false;
        }

        $this->updateServiceRequest($uuid, [
            'status' => ServiceRequestStatus::IN_PROGRESS->value,
            'program_processing_status' => data_get($response, 'program_processing_status'),
        ]);

        Session::flash('success', __('referrals.messages.taken_into_work'));

        return true;
    }

    /**
     * Fields of the stored service request the actions work with, named as in the eHealth response.
     *
     * @param  ServiceRequestRequest  $record
     * @return array<string, mixed>
     */
    protected function toServiceRequest(ServiceRequestRequest $record): array
    {
        return [
            'id' => $record->uuid,
            'status' => $record->status,
            'program_processing_status' => $record->programProcessingStatus,
            'subject' => ['identifier' => ['value' => $record->person->uuid]],
        ];
    }

    /**
     * Find the stored service request of the patient.
     *
     * @param  string  $uuid
     * @param  string  $patientUuid
     * @return ServiceRequestRequest|null  Null when the service request is not stored
     * @throws InvalidArgumentException  When the service request is stored for another patient
     */
    protected function findRecord(string $uuid, string $patientUuid): ?ServiceRequestRequest
    {
        $record = Repository::serviceRequest()->findByUuid($uuid);

        if ($record !== null && $record->person?->uuid !== $patientUuid) {
            throw new InvalidArgumentException('The stored service request belongs to another patient.');
        }

        return $record;
    }

    /**
     * Find the stored service request with its full details. The details missing locally are requested from eHealth, except
     * for a service request with an unfinished submission, whose changes they would overwrite.
     *
     * @param  string  $uuid
     * @param  string  $patientUuid
     * @return ServiceRequestRequest|null  Null when the patient is not stored
     * @throws EHealthException|EHealthConnectionException|ValidationException|Throwable
     */
    protected function findDetailedRecord(string $uuid, string $patientUuid): ?ServiceRequestRequest
    {
        $record = $this->findRecord($uuid, $patientUuid);

        if ($record === null && !Person::whereUuid($patientUuid)->exists()) {
            return null;
        }

        if ($record !== null
            && ($record->detailsSyncedAt !== null || $record->isSubmissionPending())) {
            return $record;
        }

        return $this->storeDetails($this->fetchDetails($uuid, $patientUuid), $record, $patientUuid);
    }

    /**
     * Get the validated details of the service request from eHealth.
     *
     * @param  string  $uuid
     * @param  string  $patientUuid
     * @return ServiceRequestDetails
     * @throws EHealthException|EHealthConnectionException|ValidationException
     * @throws InvalidArgumentException  When eHealth returned another service request or another patient
     */
    protected function fetchDetails(string $uuid, string $patientUuid): ServiceRequestDetails
    {
        $details = EHealth::serviceRequest()->getById($patientUuid, $uuid)->validate();

        if ($details->get('id') !== $uuid || data_get($details, 'subject.identifier.value') !== $patientUuid) {
            throw new InvalidArgumentException('The service request returned by eHealth does not match the requested one.');
        }

        return $details;
    }

    /**
     * Store the details of the service request. Details without the program status do not undo the use stored locally.
     *
     * @param  ServiceRequestDetails  $details
     * @param  ServiceRequestRequest|null  $record  Stored service request, null when there is none
     * @param  string  $patientUuid
     * @return ServiceRequestRequest|null  Null when the patient is not stored
     * @throws Throwable
     */
    protected function storeDetails(ServiceRequestDetails $details, ?ServiceRequestRequest $record, string $patientUuid): ?ServiceRequestRequest
    {
        $person = $record?->person ?? Person::whereUuid($patientUuid)->first();

        if ($person === null) {
            return null;
        }

        $isInWork = $record?->status === ServiceRequestStatus::IN_PROGRESS->value
            && $details->get('status') === ServiceRequestStatus::ACTIVE->value
            && $details->get('program_processing_status') === null;

        $storedRecord = Repository::serviceRequest()->sync($details, $person);

        if ($isInWork) {
            Repository::serviceRequest()->saveStatus($storedRecord, ServiceRequestStatus::IN_PROGRESS->value);
        }

        return $storedRecord;
    }

    /**
     * Whether eHealth lets a legal entity take the service request into work.
     *
     * @param  ServiceRequestDetails  $details
     * @return bool
     */
    protected function isAvailableForUse(ServiceRequestDetails $details): bool
    {
        return $details->get('status') === ServiceRequestStatus::ACTIVE->value
            && $details->get('program_processing_status') !== ServiceRequestProgramStatus::COMPLETED->value;
    }

    /**
     * Whether the current legal entity has already taken the service request into work.
     *
     * @param  ServiceRequestDetails  $details
     * @return bool
     */
    protected function isUsedByLegalEntity(ServiceRequestDetails $details): bool
    {
        return $details->get('program_processing_status') === ServiceRequestProgramStatus::IN_PROGRESS->value
            && data_get($details, 'used_by_legal_entity.identifier.value') === legalEntity()->uuid;
    }

    /**
     * Check in eHealth that the service can be provided under the medical program, flash the reason when it can't.
     *
     * @param  string  $uuid
     * @param  array<string, mixed>  $program  Reference to the medical program
     * @return bool
     * @throws ValidationException
     */
    protected function isProgramQualified(string $uuid, array $program): bool
    {
        try {
            $programs = EHealth::serviceRequest()->qualify($uuid, ['programs' => [$program]])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while qualifying the program of a service request');

            return false;
        }

        $rejectedProgram = $programs->first(
            static fn (ProgramQualificationDetails $details): bool
                => $details->get('status') === ProgramQualificationStatus::INVALID->value,
        );

        if ($rejectedProgram !== null) {
            Session::flash('error', __('care-plan.referral_qualify_blocked', [
                'reason' => $rejectedProgram->get('rejection_reason') ?? __('care-plan.referral_prequalify_failed'),
            ]));
        }

        return $rejectedProgram === null;
    }

    /**
     * Submit a change of the service request to eHealth. The result for a stored service request is tracked by its
     * submission, the one for a service request of a patient that is not stored is only returned.
     *
     * @param  ServiceRequestRequest|null  $record
     * @param  array<string, mixed>  $changes  Values the stored service request gets once eHealth processes the request
     * @param  callable(): EHealthResponse  $send
     * @param  string  $requiredScope
     * @param  array<string, mixed>  $operationContext
     * @return ServiceRequestDetails|array<string, mixed>|null  Null until eHealth confirms the change
     * @throws EHealthException|EHealthConnectionException|ValidationException|Throwable
     */
    protected function submit(
        ?ServiceRequestRequest $record,
        array $changes,
        callable $send,
        string $requiredScope,
        array $operationContext = []
    ): ServiceRequestDetails|array|null {
        if ($record !== null) {
            return RemoteEHealthLinksProcessing::submitOperation($record, $changes, $send, $requiredScope, $operationContext);
        }

        $response = $send()->validate();

        if ($response instanceof ServiceRequestDetails) {
            return $response;
        }

        if (JobStatus::tryFrom(strtoupper($response['status'])) === JobStatus::FAILED) {
            throw EHealth::job()->jobError(['error' => __('errors.ehealth.messages.request_error')]);
        }

        return null;
    }

    /**
     * Ask eHealth for the job of the submission and store its result once the job is processed.
     *
     * @param  EhealthLink  $submission
     * @return void
     * @throws EHealthException|EHealthConnectionException|ValidationException|Throwable
     */
    protected function finishProcessedSubmission(EhealthLink $submission): void
    {
        $job = EHealth::job()->getDetailsByHref($submission->href)->validate();

        if (in_array(strtolower($job['status']), ['pending', 'processing', 'accepted', 'queued'], true)) {
            return;
        }

        RemoteEHealthLinksProcessing::finishSubmission(
            $submission,
            $job,
            Auth::user(),
            legalEntity(),
            Session::get(config('ehealth.api.oauth.bearer_token')),
        );

        $submission->refresh()->load('job');
    }

    /**
     * Show why eHealth rejected the submission.
     *
     * @param  EhealthLink  $submission
     * @param  string  $logMessage
     * @return void
     */
    protected function showRejection(EhealthLink $submission, string $logMessage): void
    {
        $job = $submission->job->response_data ?? [];
        $job['error'] ??= $submission->error ?? __('referrals.messages.operation_failed');

        EHealth::job()->jobError($job)->handle($logMessage);
    }

    /**
     * Write the number of a service request the way eHealth does: groups of four characters separated by hyphens.
     *
     * @param  string  $requisition
     * @return string
     */
    protected function formatRequisition(string $requisition): string
    {
        $characters = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $requisition));

        return implode('-', str_split($characters, 4));
    }

    /**
     * Log an unexpected failure and flash the validation error behind it or the general message.
     *
     * @param  Throwable  $exception
     * @param  string  $logMessage
     * @param  string|null  $flashMessage  Message shown instead of the general one
     * @return void
     */
    protected function handleOperationErrors(Throwable $exception, string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, [
            'class' => static::class,
            'exception' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        Session::flash('error', $exception instanceof ValidationException
            ? $exception->validator->errors()->first()
            : ($flashMessage ?? __('referrals.messages.operation_failed')));
    }
}
