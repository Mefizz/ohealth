<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Classes\eHealth\Api\Approval as ApprovalApi;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Contracts\SubmittedToEHealth;
use App\Core\EHealthJob;
use App\Dto\Approval\EhealthCreate as ApprovalCreateData;
use App\Dto\Approval\ModelRequest as ApprovalRequestData;
use App\Dto\CarePlan\ModelProcessed as CarePlanProcessedData;
use App\Dto\CarePlanActivity\ModelProcessed as CarePlanActivityProcessedData;
use App\Dto\DeviceRequest\Model as DeviceRequestData;
use App\Dto\Episode\ModelCancel as EpisodeCancelData;
use App\Dto\Episode\ModelClose as EpisodeCloseData;
use App\Dto\ServiceRequest\ModelProcessed as ServiceRequestProcessedData;
use App\Enums\CarePlanStatus;
use App\Enums\Episode\Status as EpisodeStatus;
use App\Enums\JobStatus;
use App\Enums\MedicalEvents\ApprovalOperation;
use App\Enums\ResponseStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\EhealthJob as EhealthJobModel;
use App\Models\EhealthLink;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Procedure;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\User;
use App\Notifications\RemoteEHealthLinksNotification;
use App\Repositories\MedicalEvents\Repository;
use App\Repositories\Repository as CoreRepository;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class RemoteEHealthLinksProcessing extends EHealthJob
{
    public const string BATCH_NAME = 'RemoteEHealthLinksProcessing';

    public const string SCOPE_REQUIRED = 'approval:create';

    public const string SCOPE_DEVICE_REQUEST_SMS = 'device_request:resend'; // Scope of the SMS about a device request sent again

    protected const int TIME_TO_RETRY = 5; // Time in seconds to wait before retrying the job

    protected const int MAX_TIME_TO_RETRY = 300; // Longest time in seconds to wait between polls of a pending job

    protected const int POLLING_HOURS = 24; // How long the job is polled while eHealth keeps it pending

    /**
     * Exceptions allowed before the job fails, so polls released while the job is pending are not counted against it.
     *
     * @var int
     */
    public int $maxExceptions = 3;

    protected bool $stillPending = false;
    public function __construct(
        public EhealthLink $eHealthLink,
        public ?LegalEntity $legalEntity,
        protected ?EHealthJob $nextEntity = null,
        public bool $standalone = false,
    ) {
        parent::__construct(legalEntity: $legalEntity, nextEntity: $nextEntity, standalone: $standalone);
    }

    /**
     * Mark the signed record as submitted before it is sent to eHealth, so it is not signed again while the result is unknown.
     *
     * @param  SubmittedToEHealth  $record
     * @param  array  $requestData  Data that was signed
     * @return EhealthLink
     */
    public static function startSubmission(SubmittedToEHealth $record, array $requestData): EhealthLink
    {
        return $record->ehealthLinks()->create([
            'ehealth_job_id' => EhealthJobModel::create([
                'processing_method' => ResponseStatus::ASYNC->name,
                'status' => JobStatus::PENDING->value,
                'request_data' => $requestData,
            ])->id,
            'entity' => 'job',
            'status' => JobStatus::PENDING->value,
        ]);
    }

    /**
     * Track the job the signed record was submitted to eHealth with, so the record gets its signed status once eHealth processes it.
     *
     * @param  EhealthLink  $link
     * @param  array  $responseData
     * @return void
     * @throws Throwable
     */
    public static function track(EhealthLink $link, array $responseData): void
    {
        $link->job->update(['response_data' => $responseData]);
        $link->update(['href' => $responseData['links'][0]['href']]);

        self::follow($link, legalEntity(), Auth::user(), (string) Session::get(config('ehealth.api.oauth.bearer_token')));
    }

    /**
     * Queue the job that sends the request of the link, unless it is already sent, and follows it until eHealth finishes it.
     *
     * @param  EhealthLink  $link
     * @param  LegalEntity  $legalEntity
     * @param  User  $user  User the request is made for
     * @param  string  $bearerToken
     * @return void
     * @throws Throwable
     */
    public static function follow(EhealthLink $link, LegalEntity $legalEntity, User $user, string $bearerToken): void
    {
        Bus::batch([new self(eHealthLink: $link, legalEntity: $legalEntity, standalone: true)])
            ->withOption('legal_entity_id', $legalEntity->id)
            ->withOption('token', Crypt::encryptString($bearerToken))
            ->withOption('user', $user)
            ->name(self::BATCH_NAME)
            ->onQueue('sync')
            ->dispatch();
    }

    /**
     * Finish the submission of a signed record once eHealth processed its job. An accepted one gets the status it was signed with,
     * so it leaves the draft status. A rejected one stays a draft the user can fix and sign again.
     *
     * @param  EhealthLink  $link
     * @param  array  $jobData  Processing details of the job
     * @param  User  $user  User notified about the result
     * @return void
     * @throws Throwable
     */
    public static function finishSubmission(EhealthLink $link, array $jobData, User $user, ?LegalEntity $legalEntity = null, ?string $bearerToken = null): void
    {
        // Both the queued job and the user opening the details finish it, so whichever comes second leaves it as it is
        if ($link->status !== JobStatus::PENDING->value) {
            return;
        }

        $record = $link->linkable;
        $status = strtolower((string) $jobData['status']);
        $statusCode = $jobData['status_code'] ?? null;

        [$signedStatus, $processedMessage, $rejectedMessage] = self::submissionDetails($link, $record);

        if ($record instanceof CarePlan || $record instanceof CarePlanActivity || $record instanceof ServiceRequestRequest || $record instanceof DeviceRequestRequest) {
            $isInpatientPlanCreated = $status === 'processed' && $record instanceof CarePlan && $legalEntity !== null && filled($bearerToken)
                && data_get($link->job->request_data, 'resource.status') === CarePlanStatus::DRAFT->value
                && $signedStatus === CarePlanStatus::PENDING->value;

            if (self::finishRecordSubmission($link, $jobData)) {
                $message = $record instanceof DeviceRequestRequest && $status === 'processed'
                        && data_get($link->job->request_data, 'requiredScope', 'device_request:write') === 'device_request:write'
                    ? $record->refresh()->creationMessage()
                    : __($status === 'processed' ? $processedMessage : $rejectedMessage);
                $user->notify(new RemoteEHealthLinksNotification($message, $status === 'processed' ? 'success' : 'error'));

                $requestLink = $record instanceof CarePlanActivity
                    ? EhealthLink::find(data_get($link->job->request_data, 'operationContext.requestLinkId'))
                    : null;

                if ($requestLink?->status === JobStatus::PENDING->value) {
                    $error = $jobData['error'] ?? ['message' => __('referrals.activity_not_created')];

                    if ($status === 'processed') {
                        try {
                            self::follow($requestLink, $legalEntity, $user, $bearerToken);
                            $error = null;
                        } catch (Throwable $exception) {
                            $error = ['message' => __('referrals.request_not_sent')];
                            Log::warning('Service request signed with its activity could not be queued', ['submissionId' => $requestLink->id, 'exceptionType' => $exception::class]);
                        }
                    }

                    if ($error !== null) {
                        self::finishRecordSubmission($requestLink, [
                            'status' => JobStatus::FAILED->value,
                            'status_code' => $statusCode,
                            'error' => $error,
                        ]);
                    }
                }

                if ($isInpatientPlanCreated && $record->refresh()->isInpatientOf($legalEntity)) {
                    self::requestInpatientAccess($record, $legalEntity, $user, $bearerToken);
                }
            }

            return;
        }

        // Any final status but processed rejects the record, so one the job statuses don't know is stored as failed
        $link->job()->update([
            'status' => JobStatus::tryFrom(strtoupper($status))?->value ?? JobStatus::FAILED->value,
        ]);

        if ($status === 'processed') {
            // A closing or a cancellation changes an episode that is no draft, so it is stored as eHealth processed it.
            // A closing finished after a sync already stored the episode as cancelled leaves it cancelled
            if ($record instanceof Episode && $signedStatus === EpisodeStatus::CLOSED->value) {
                Repository::episode()->markAsClosed($record, objectMapper()->map($link->job, EpisodeCloseData::class));
            } elseif ($record instanceof Episode && $signedStatus === EpisodeStatus::ENTERED_IN_ERROR->value) {
                Repository::episode()->markAsEnteredInError($record, objectMapper()->map($link->job, EpisodeCancelData::class));
            } else {
                // A sync can store a newer status before the job is finished, so the signed one is set only while the stored
                // record is still a draft, checked by the same query that writes it
                $record->newQuery()->whereKey($record->getKey())->whereStatus('draft')->update(['status' => $signedStatus]);
            }

            // Marked only once the status is set, so a record eHealth accepted is never signed again as a draft
            $link->update(['status' => JobStatus::PROCESSED->value]);

            $user->notify(new RemoteEHealthLinksNotification(__($processedMessage), 'success'));

            return;
        }

        $error = $jobData['error'] ?? null;
        $errorDetails = is_array($error) ? $error : ['message' => $error ?? __('errors.ehealth.messages.request_error')];

        $link->update([
            'status' => JobStatus::FAILED->value,
            'error' => $errorDetails,
            'error_code' => $statusCode,
        ]);

        Log::error('EHealthLink: eHealth rejected a signed record', [
            'eHealthLinkId' => $link->id,
            'linkableType' => $record::class,
            'statusCode' => $statusCode,
            'error' => $error,
        ]);

        $user->notify(new RemoteEHealthLinksNotification(__($rejectedMessage), 'error'));
    }

    /**
     * Request the access of the author to the inpatient care plan eHealth has just created. The care plan stays created
     * when the request can not be queued, the author can request the access on its page.
     *
     * @param  CarePlan  $carePlan
     * @param  LegalEntity  $legalEntity
     * @param  User  $user
     * @param  string  $bearerToken
     * @return void
     */
    protected static function requestInpatientAccess(CarePlan $carePlan, LegalEntity $legalEntity, User $user, string $bearerToken): void
    {
        $link = null;

        try {
            $link = Repository::approval()->saveRequest(
                objectMapper()->map($carePlan, ApprovalRequestData::class),
                $carePlan,
                ApprovalOperation::INPATIENT_ACCESS,
            );

            if ($link !== null) {
                self::follow($link, $legalEntity, $user, $bearerToken);
            }
        } catch (Throwable $exception) {
            $link?->markAsFailed();
            Log::warning('Access to an inpatient care plan could not be queued', ['carePlanId' => $carePlan->id, 'exceptionType' => $exception::class]);
        }
    }

    /**
     * Store the result of the submitted change of a care plan, an activity, a service or device request once: the details
     * eHealth returned or, without them, the values the change was requested with.
     *
     * @param  EhealthLink  $link
     * @param  array  $jobData  Processing details of the job
     * @return bool  False when the submission has already been finished
     * @throws InvalidArgumentException  When eHealth returned another record
     * @throws Throwable
     */
    public static function finishRecordSubmission(EhealthLink $link, array $jobData): bool
    {
        return DB::transaction(static function () use ($link, $jobData): bool {
            $link = EhealthLink::whereKey($link->id)->lockForUpdate()->firstOrFail();

            if ($link->status !== JobStatus::PENDING->value) {
                return false;
            }

            $record = $link->linkable;
            $isSms = data_get($link->job->request_data, 'requiredScope') === self::SCOPE_DEVICE_REQUEST_SMS;

            if (strtolower((string) $jobData['status']) !== 'processed') {
                $link->markAsRejected($jobData);

                if ($isSms) {
                    Repository::deviceRequest()->deleteSmsAttempt($record->uuid);
                }

                return true;
            }

            $details = $jobData['response_data'] ?? ($jobData['result'] ?? null);

            if ($details instanceof Collection && $details->get('id') !== $record->uuid) {
                throw new InvalidArgumentException('The processed record does not match the submitted one.');
            }

            match (true) {
                $record instanceof CarePlan => $details instanceof CarePlanDetails
                    ? CoreRepository::carePlan()->sync($details, $record->personId, $record->legalEntityId)
                    : CoreRepository::carePlan()->storeProcessed($record, objectMapper()->map($link->job, CarePlanProcessedData::class)),
                $record instanceof CarePlanActivity => $details instanceof CarePlanActivityDetails
                    ? CoreRepository::carePlanActivity()->sync($details, $record->carePlan)
                    : CoreRepository::carePlanActivity()->storeProcessed($record, objectMapper()->map($link->job, CarePlanActivityProcessedData::class)),
                $record instanceof ServiceRequestRequest => Repository::serviceRequest()->storeProcessed(
                    $record,
                    objectMapper()->map($link->job, ServiceRequestProcessedData::class),
                    $details instanceof ServiceRequestDetails ? $details : null,
                ),
                $details instanceof DeviceRequestDetails => Repository::deviceRequest()->save(
                    objectMapper()->map($details, DeviceRequestData::class),
                    $record,
                ),
                default => Repository::deviceRequest()->saveStatus($record, $link->job->request_data['changes']['status']),
            };

            if (isset($jobData['carePlanResource'])) {
                CoreRepository::carePlan()->sync(
                    $jobData['carePlanResource'],
                    $record->carePlan->personId,
                    $record->carePlan->legalEntityId,
                );
            }

            if (isset($jobData['carePlanActivityResource'])) {
                $activity = $record->carePlanActivity($link->job->request_data['legalEntityId']);

                if ($activity !== null) {
                    CoreRepository::carePlanActivity()->sync($jobData['carePlanActivityResource'], $activity->carePlan);
                }
            }

            if ($isSms) {
                Repository::deviceRequest()->markSmsAsResent($record);
            }

            $link->markAsProcessed($jobData);

            return true;
        });
    }

    /**
     * Keep polling the job while eHealth keeps it pending, rather than for a fixed number of attempts.
     *
     * @return DateTimeInterface
     */
    public function retryUntil(): DateTimeInterface
    {
        return CarbonImmutable::now()->addHours(self::POLLING_HOURS);
    }

    /**
     * Get data from EHealth API.
     *
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse|null
     * @throws EHealthResponseException|EHealthValidationException
     */
    protected function sendRequest(string $token): PromiseInterface|EHealthResponse|null
    {
        $signedContent = $this->pendingSignedContent();

        if ($signedContent !== null) {
            return $this->sendServiceRequest($signedContent, $token);
        }

        if ($this->isUnsentInpatientAccess()) {
            return $this->sendInpatientAccess($token);
        }

        $entity = $this->eHealthLink->entity;

        switch ($entity) {
            case 'job':
                $jobHref = (string) $this->eHealthLink->href;
                $jobUuid = basename($jobHref);
                $jobApi = EHealth::job()->withToken($token);

                try {
                    return $jobApi->getDetails($jobUuid);
                } catch (EHealthResponseException $exception) {
                    if ($exception->response->status() !== 404) {
                        throw $exception;
                    }

                    return $jobApi->getDetailsByHref($jobHref);
                }
                // TODO: fill the entities below with the correct API calls and data processing logic
            case 'encounter':
                return null;
            case 'condition':
                return null;
            case 'observation':
                return null;
            case 'allergy_intolerance':
                return null;
            case 'immunization':
                return null;
            case 'risk_assessment':
                return null;
            case 'device':
                return null;
            case 'medication_statement':
                return null;
            case 'medication_administration':
                return null;
            case 'diagnostic_report':
                return null;
            case 'procedure':
                return null;
            case 'specimen':
                return null;
            case 'device_dispense':
                return null;
            case 'device_association':
                return null;
            case 'detected_issue':
                return null;
            default:
                throw new InvalidArgumentException("Unsupported entity type: $entity");
        }
    }

    /**
     * Signed content of the service request that waits for the activity it is based on, null for the other submissions.
     * The link is read again, since a released job keeps it as it was when the job was dispatched.
     *
     * @return string|null
     */
    protected function pendingSignedContent(): ?string
    {
        if (!$this->eHealthLink->linkable instanceof ServiceRequestRequest) {
            return null;
        }

        $link = $this->eHealthLink->refresh();
        $signedContent = data_get($link->job->request_data, 'operationContext.signedContent');

        return $link->href === null && $signedContent !== null ? Crypt::decryptString($signedContent) : null;
    }

    /**
     * Send the service request signed together with the activity it is based on, once eHealth has created the activity.
     * A service request eHealth already has is requested instead, null is returned when eHealth refuses to create it.
     *
     * @param  string  $signedContent
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse|null
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException
     */
    protected function sendServiceRequest(string $signedContent, string $token): PromiseInterface|EHealthResponse|null
    {
        $serviceRequest = $this->eHealthLink->linkable;
        $patientUuid = $serviceRequest->person->uuid;

        try {
            return EHealth::serviceRequest()->withToken($token)->createSigned($patientUuid, [
                'signed_data' => $signedContent,
                'signed_data_encoding' => 'base64',
            ]);
        } catch (EHealthValidationException $exception) {
            if ($exception->isDuplicateReferralError()) {
                return EHealth::serviceRequest()->withToken($token)->getById($patientUuid, $serviceRequest->uuid);
            }

            $this->rejectServiceRequest($exception->getDetails()['error'] ?? ['message' => $exception->getMessage()]);
        } catch (EHealthResponseException $exception) {
            if ($exception->getCode() >= 500 || in_array($exception->getCode(), [408, 429], true)) {
                throw $exception;
            }

            $this->rejectServiceRequest(['message' => $exception->getMessage()], $exception->getCode());
        }

        return null;
    }

    /**
     * Store the service request eHealth has created at once, or go on with polling the job that creates it.
     *
     * @param  EHealthResponse  $response
     * @return void
     * @throws Throwable
     */
    protected function processSentServiceRequest(EHealthResponse $response): void
    {
        $data = $response->validate();

        if ($data instanceof ServiceRequestDetails) {
            self::finishSubmission($this->eHealthLink, ['status' => 'processed', 'result' => $data], $this->user, $this->legalEntity, $this->token);
            $this->eHealthLink->linkable->carePlanActivity($this->legalEntity->id)?->markInProgress();

            return;
        }

        $jobLink = array_find($data['links'], static fn(array $link): bool => str_contains(strtolower($link['href']), '/jobs/'));

        if ($jobLink === null) {
            Log::warning('Submitted service request has no trackable job', ['submissionId' => $this->eHealthLink->id]);

            return;
        }

        $this->eHealthLink->markAsSent($data, $jobLink['href']);
        $this->stillPending = true;
        $this->release(self::TIME_TO_RETRY);
    }

    /**
     * Leave the refused service request a draft, so that the user can fix it and sign it again under the created activity.
     *
     * @param  array  $error
     * @param  int|null  $statusCode
     * @return void
     * @throws Throwable
     */
    protected function rejectServiceRequest(array $error, ?int $statusCode = null): void
    {
        self::finishSubmission(
            $this->eHealthLink,
            ['status' => JobStatus::FAILED->value, 'status_code' => $statusCode, 'error' => $error],
            $this->user,
        );
    }

    /**
     * Whether the link is a request for the access to an inpatient care plan that is not sent yet. The link is read again,
     * since a released job keeps it as it was when the job was dispatched.
     *
     * @return bool
     */
    protected function isUnsentInpatientAccess(): bool
    {
        if (!$this->eHealthLink->linkable instanceof Approval) {
            return false;
        }

        $link = $this->eHealthLink->refresh();

        return $link->href === null
            && $link->status === JobStatus::PENDING->value
            && $link->approvalOperation()?->isInpatient() === true;
    }

    /**
     * Create the approval of an inpatient care plan or confirm the created one, which needs no code of the patient.
     *
     * @param  string  $token
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException
     */
    protected function sendInpatientAccess(string $token): PromiseInterface|EHealthResponse
    {
        $approval = $this->eHealthLink->linkable;
        $patientUuid = $approval->approvable->person->uuid;

        if ($this->eHealthLink->approvalOperation() === ApprovalOperation::INPATIENT_ACCESS) {
            return EHealth::approval()->withToken($token)->createApproval(
                $patientUuid,
                objectMapper()->map($approval, ApprovalCreateData::class)->toArray(),
            );
        }

        try {
            return EHealth::approval()->withToken($token)->verify($patientUuid, $approval->uuid, []);
        } catch (EHealthResponseException $exception) {
            if (!ApprovalApi::isAlreadyVerified($exception)) {
                throw $exception;
            }

            return EHealth::approval()->withToken($token)->getApprovalDetails($patientUuid, $approval->uuid);
        }
    }

    /**
     * Follow the job of a request about an approval or store its result.
     *
     * @param  EHealthResponse  $response
     * @return void
     * @throws Throwable
     */
    protected function processSentInpatientAccess(EHealthResponse $response): void
    {
        $data = $response->validate();

        if ($response->getStatusCode() === 202) {
            $this->eHealthLink->markAsSent($data, $data['links'][0]['href']);
            $this->stillPending = true;
            $this->release(self::TIME_TO_RETRY);
        } else {
            $this->finishApprovalOperation($data->all());
        }
    }

    /**
     * Store the result of the processed request about an approval. The approval of an inpatient care plan is confirmed at once.
     *
     * @param  array  $data  Validated response to the request or processing details of its job
     * @return void
     * @throws Throwable
     */
    protected function finishApprovalOperation(array $data): void
    {
        $link = $this->eHealthLink;
        $operation = $link->approvalOperation();

        if ($operation === ApprovalOperation::CANCEL) {
            Repository::approval()->markCancelled($link->linkable->uuid);
        } elseif ($operation?->isConfirmation() === true) {
            if (($data['is_verified'] ?? true) === false) {
                throw new RuntimeException('eHealth has not confirmed the approval.');
            }

            Repository::approval()->markAsVerified($link->linkable);
        } elseif ($operation !== ApprovalOperation::RESEND_SMS) {
            $details = ApprovalApi::validateResourceData($data);
            $approval = Repository::approval()->saveCreated($link, $details);
            $data = $details->all();

            if ($operation === ApprovalOperation::INPATIENT_ACCESS && !$approval->grantsAccess()) {
                $link->job->update(['request_data' => ['operation' => ApprovalOperation::INPATIENT_CONFIRMATION->value]]);
                $link->update(['href' => null]);
                $this->processSentInpatientAccess($this->sendInpatientAccess($this->token));

                return;
            }
        }

        $link->refresh()->markAsProcessed($data);
    }

    /**
     * Store that eHealth rejected the request about an approval. An approval that was not created is not kept waiting.
     *
     * @param  array  $responseData  Processing details of the job
     * @return void
     */
    protected function rejectApprovalOperation(array $responseData): void
    {
        $this->eHealthLink->markAsRejected($responseData);

        if (in_array($this->eHealthLink->approvalOperation(), [ApprovalOperation::REQUEST, ApprovalOperation::INPATIENT_ACCESS], true)) {
            $this->eHealthLink->linkable->update(['status' => JobStatus::FAILED->value]);
            $this->user->notify(new RemoteEHealthLinksNotification(
                __('patients.errors.approval_not_created') . ' ' . (new EHealthValidationException($responseData))->getFormattedMessage(),
                'error',
            ));
        }
    }

    /**
     * Store or update data in the database.
     *
     * @param  EHealthResponse|null  $response
     * @return void
     * @throws Throwable
     */
    protected function processResponse(?EHealthResponse $response): void
    {
        if (\is_null($response)) {
            return;
        }

        if ($this->pendingSignedContent() !== null) {
            $this->processSentServiceRequest($response);

            return;
        }

        if ($this->isUnsentInpatientAccess()) {
            $this->processSentInpatientAccess($response);

            return;
        }

        $responseData = $response->validate();
        $statusCode = $responseData['status_code'] ?? $response->getStatusCode() ?? null;
        $status = strtolower((string) ($responseData['status'] ?? ''));

        if (in_array($status, ['pending', 'processing', 'accepted', 'queued'], true)) {
            $this->stillPending = true;

            // The wait doubles with each poll, so a job eHealth processes for long is not polled every few seconds
            $this->release(min(self::TIME_TO_RETRY * 2 ** ($this->attempts() - 1), self::MAX_TIME_TO_RETRY));

            return;
        }

        if ($this->eHealthLink->linkable instanceof SubmittedToEHealth) {
            $record = $this->eHealthLink->linkable;
            $detailsPending = false;
            try {
                if ($status === 'processed' && ($record instanceof CarePlan || $record instanceof CarePlanActivity)) {
                    $plan = $record instanceof CarePlan ? $record : $record->carePlan;
                    $responseData['response_data'] = $record instanceof CarePlan
                        ? EHealth::carePlan()->withToken($this->token)->getDetails($plan->person->uuid, $plan->uuid)->validate()
                        : EHealth::carePlanActivity()->withToken($this->token)->getDetails($plan->person->uuid, $plan->uuid, $record->uuid)->validate();
                }
                if ($status === 'processed' && $record instanceof CarePlanActivity
                    && data_get($this->eHealthLink->job->request_data, 'changes.status') === 'scheduled') {
                    $plan = $record->carePlan;
                    $responseData['carePlanResource'] = EHealth::carePlan()->withToken($this->token)
                        ->getDetails($plan->person->uuid, $plan->uuid)->validate();
                }
                if ($status === 'processed' && $record instanceof ServiceRequestRequest && !empty($responseData['links'])) {
                    $responseData['response_data'] = EHealth::serviceRequest()->withToken($this->token)
                        ->getById($record->person->uuid, $record->uuid)->validate();
                }
                if ($status === 'processed' && $record instanceof DeviceRequestRequest) {
                    $responseData['response_data'] = EHealth::deviceRequest()->withToken($this->token)
                        ->getById($record->person->uuid, $record->uuid)->validate()->except('urgent');
                }
                if ($status === 'processed' && $this->legalEntity !== null
                    && ($record instanceof ServiceRequestRequest || $record instanceof DeviceRequestRequest)) {
                    $activity = $record->carePlanActivity($this->legalEntity->id);
                    if ($activity !== null) {
                        $responseData['carePlanActivityResource'] = EHealth::carePlanActivity()->withToken($this->token)
                            ->getDetails($activity->carePlan->person->uuid, $activity->carePlan->uuid, $activity->uuid)->validate();
                    }
                }
            } catch (EHealthConnectionException|EHealthResponseException|ValidationException $exception) {
                $detailsPending = true;
                $responseData['detailSyncPending'] = true;
                Log::warning('Confirmed clinical operation details could not be refreshed', ['eHealthLinkId' => $this->eHealthLink->id, 'exceptionType' => $exception::class]);
            }
            self::finishSubmission($this->eHealthLink->refresh(), $responseData, $this->user, $this->legalEntity, $this->token);
            if ($detailsPending) {
                $this->user->notify(new RemoteEHealthLinksNotification(__('care-plan.submission_details_pending'), 'warning'));
            }

            return;
        }

        if ($this->eHealthLink->approvalOperation() !== null) {
            if ($status === 'processed' && in_array((int) $statusCode, [200, 201, 204], true)) {
                $this->finishApprovalOperation($responseData);
            } else {
                $this->rejectApprovalOperation($responseData);
            }

            return;
        }

        if ($status === 'processed' && in_array((int) $statusCode, [200, 201], true)) {
            if ($this->eHealthLink->linkable instanceof Approval) {
                $this->finishApprovalOperation($responseData);
            }

            return;
        } elseif (strtolower($status) === strtolower(JobStatus::FAILED->value)) {
            if ($this->eHealthLink->linkableType === Approval::class) {
                $this->eHealthLink->linkable->update(['status' => JobStatus::FAILED->value]);
            }

            $this->eHealthLink->job()->update(['status' => strtoupper($status)]);

            $this->eHealthLink->update(
                [
                    'status' => strtoupper($status),
                    'error' => $responseData['error'] ?? null,
                    'error_code' => $statusCode ?? null,
                ],
            );

            Log::error('EHealthLink: EHealth reject an link request', [
                'eHealthLinkId' => $this->eHealthLink->id,
                'statusCode' => $statusCode,
                'error' => $responseData['error'] ?? null,
            ]);
        }

        // Send notification to the user about the failed request but job will not be retried, so we don't need to release it back to the queue
        if ($this->eHealthLink->linkableType === Approval::class) {
            $message = __('patients.errors.approval_not_created') . ' ' . (new EHealthValidationException($responseData))->getFormattedMessage();

            $this->user->notify(new RemoteEHealthLinksNotification($message, 'error'));

            return;
        }

        $this->user->notify(new RemoteEHealthLinksNotification(__('EhealthLink: система eHealth відхилила запит'), (string) $statusCode));
    }

    /**
     * Finish a failed request about an approval of a care plan, so that its page does not keep waiting for an exhausted job,
     * and a service request that could not be sent after its activity, so that it can be signed again.
     *
     * @param  Throwable|null  $exception
     * @return void
     */
    public function failed(?Throwable $exception): void
    {
        $operation = $this->eHealthLink->refresh()->approvalOperation();

        if ($operation !== null) {
            $this->eHealthLink->markAsFailed();
        }

        if ($operation?->isInpatient() === true) {
            ($this->user ?? $this->batch()->options['user'])
                ->notify(new RemoteEHealthLinksNotification(__('care-plan.inpatient_access_failed'), 'error'));
        }

        if ($operation !== null) {
            return;
        }

        if ($this->pendingSignedContent() !== null) {
            $this->user ??= $this->batch()->options['user'];
            $this->rejectServiceRequest(['message' => __('referrals.request_not_sent')]);

            return;
        }

        parent::failed($exception);
    }

    protected function getAdditionalMiddleware(): array
    {
        return [
            new RateLimited('ehealth-remote-job-get'),
        ];
    }

    /**
     * Get next entity job if needed.
     *
     * @return EHealthJob|null
     */
    protected function getNextEntityJob(): ?EHealthJob
    {
        if ($this->stillPending || $this->standalone) {
            return null;
        }

        return $this->nextEntity ?? new CompleteSync($this->legalEntity, isFirstLogin: $this->isFirstLogin);
    }

    /**
     * A standalone job follows a single submitted request, which is no synchronization of the legal entity,
     * so the legal entity sync status is left as it is.
     *
     * @param  JobStatus  $status
     * @return void
     */
    protected function setEntityStatus(JobStatus $status): void
    {
        if ($this->standalone) {
            return;
        }

        parent::setEntityStatus($status);
    }

    /**
     * Get the status the record was signed with and the lang keys of the messages about eHealth accepting and rejecting it.
     *
     * @param  EhealthLink  $link
     * @param  SubmittedToEHealth  $record
     * @return array
     */
    private static function submissionDetails(EhealthLink $link, SubmittedToEHealth $record): array
    {
        $signedData = $link->job->request_data;

        return match ($record::class) {
            CarePlan::class, CarePlanActivity::class, ServiceRequestRequest::class => [
                $signedData['changes']['status'],
                'care-plan.submission_processed',
                'care-plan.submission_rejected',
            ],
            DeviceRequestRequest::class => [
                $signedData['changes']['status'],
                ...match ($signedData['requiredScope'] ?? 'device_request:write') {
                    'device_request:write' => ['care-plan.submission_processed', 'care-plan.submission_rejected'],
                    self::SCOPE_DEVICE_REQUEST_SMS => ['device-requests.messages.sms_resent', 'device-requests.messages.sms_rejected'],
                    default => ['device-requests.messages.status_changed', 'device-requests.messages.status_change_rejected'],
                },
            ],
            Encounter::class => [
                $signedData['encounter']['status'],
                'encounters.messages.package_processed',
                'encounters.messages.package_rejected',
            ],
            Procedure::class => [
                $signedData['status'],
                'procedures.messages.create_processed',
                'procedures.messages.create_rejected',
            ],
            DiagnosticReport::class => [
                $signedData['diagnostic_report']['status'],
                'diagnostic-reports.messages.create_processed',
                'diagnostic-reports.messages.create_rejected',
            ],
            Episode::class => match ($signedData['status']) {
                EpisodeStatus::CLOSED->value => [
                    $signedData['status'],
                    'episodes.messages.close_processed',
                    'episodes.messages.close_rejected',
                ],
                EpisodeStatus::ENTERED_IN_ERROR->value => [
                    $signedData['status'],
                    'episodes.messages.cancel_processed',
                    'episodes.messages.cancel_rejected',
                ],
                default => [
                    $signedData['status'],
                    'episodes.messages.create_processed',
                    'episodes.messages.create_rejected',
                ],
            },
        };
    }

    protected function requiredScope(): string
    {
        if ($this->eHealthLink->linkable instanceof ServiceRequestRequest) {
            return $this->eHealthLink->job->request_data['requiredScope'] ?? 'service_request:write';
        }

        if ($this->eHealthLink->linkable instanceof DeviceRequestRequest) {
            return $this->eHealthLink->job->request_data['requiredScope'] ?? 'device_request:write';
        }

        // The job of a submitted episode is only read, so any session allowed to read jobs can follow it
        if ($this->eHealthLink->linkable instanceof Episode) {
            return 'job:read';
        }

        return $this->eHealthLink->linkable instanceof CarePlan
            || $this->eHealthLink->linkable instanceof CarePlanActivity
            ? 'care_plan:write'
            : parent::requiredScope();
    }

    /**
     * Send the change of the record to eHealth and track the job processing it. The submission whose receipt is
     * malformed stays pending, since eHealth has already accepted it.
     *
     * @param  CarePlan|CarePlanActivity|ServiceRequestRequest|DeviceRequestRequest  $record
     * @param  array  $changes
     * @param  callable(): EHealthResponse  $send
     * @param  string|null  $requiredScope
     * @param  array  $operationContext
     * @return CarePlanDetails|CarePlanActivityDetails|ServiceRequestDetails|DeviceRequestDetails|array|null  Null while the result is not known
     * @throws EHealthConnectionException|EHealthResponseException|EHealthValidationException|Throwable
     */
    public static function submitOperation(CarePlan|CarePlanActivity|ServiceRequestRequest|DeviceRequestRequest $record, array $changes, callable $send, ?string $requiredScope = null, array $operationContext = []): CarePlanDetails|CarePlanActivityDetails|ServiceRequestDetails|DeviceRequestDetails|array|null
    {
        $link = match (true) {
            $record instanceof ServiceRequestRequest => Repository::serviceRequest()
                ->beginSubmission($record, $changes, $requiredScope ?? 'service_request:write', $operationContext),
            $record instanceof DeviceRequestRequest => Repository::deviceRequest()
                ->beginSubmission($record, $changes, $requiredScope ?? 'device_request:write', $operationContext),
            default => CoreRepository::carePlan()->beginSubmission($record, $changes, $operationContext),
        };

        if ($link === null) {
            throw ValidationException::withMessages(['submission' => __('care-plan.submission_pending')]);
        }

        try {
            $response = $send();
        } catch (Throwable $exception) {
            // A timeout or server failure may follow acceptance. Keep the duplicate guard until reconciliation.
            if ($exception instanceof EHealthValidationException
                || ($exception instanceof EHealthResponseException && $exception->getCode() >= 400 && $exception->getCode() < 500 && $exception->getCode() !== 408)) {
                $link->markAsFailed();
            } else {
                Log::warning('Clinical submission outcome is unconfirmed', [
                    'submissionId' => $link->id, 'exceptionType' => $exception::class, 'responseCode' => $exception->getCode(),
                ]);
                Session::flash('warning', __('care-plan.submission_unconfirmed'));
            }
            throw $exception;
        }
        try {
            $data = $response->validate();
        } catch (ValidationException $exception) {
            Log::warning('Clinical submission receipt is malformed', [
                'submissionId' => $link->id, 'fields' => array_keys($exception->errors()),
            ]);
            Session::flash('warning', __('care-plan.submission_unconfirmed'));

            return null;
        }
        $status = strtolower((string) ($data['status'] ?? ''));
        if (isset($data['error']) || in_array($status, ['failed', 'rejected', 'error'], true)) {
            $link->markAsFailed();
            throw new EHealthValidationException($data, $response->errorTranslator());
        }
        $jobLink = collect($data['links'] ?? [])->first(static fn(array $candidate): bool => str_contains(strtolower((string) ($candidate['href'] ?? '')), '/jobs/'));
        if ($jobLink !== null) {
            $data['links'] = [$jobLink, ...array_values(array_filter($data['links'], static fn(array $candidate): bool => $candidate !== $jobLink))];
            self::track($link, $data);

            return null;
        }
        if ($data === [] || in_array($status, ['pending', 'processing', 'accepted', 'queued'], true) || $response->getStatusCode() === 202) {
            $link->job()->update(['response_data' => $data]);
            Log::warning('Clinical submission has no trackable job', ['submissionId' => $link->id, 'responseStatus' => $status]);
            Session::flash('warning', __('care-plan.submission_unconfirmed'));

            return null;
        }
        self::finishSubmission($link, ['status' => 'processed', 'result' => $data], Auth::user(), legalEntity(), Session::get(config('ehealth.api.oauth.bearer_token')));

        return $data;
    }
}
