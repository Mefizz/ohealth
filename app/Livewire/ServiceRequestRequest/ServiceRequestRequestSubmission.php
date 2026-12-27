<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationGetMany;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\CarePlanActivity\Ehealth as ActivityEhealthData;
use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Dto\ServiceRequest\Ehealth as EhealthData;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\Signature\SignatureException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\CarePlanActivityRepository;
use App\Repositories\MedicalEvents\Repository;
use App\Traits\LogsExceptions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Signs the stored drafts of service requests of a patient issued by the current legal entity, submits them to eHealth
 * and stores the service requests as eHealth keeps them. The pages with the drafts open it by events and reload
 * the drafts once a service request is changed.
 */
class ServiceRequestRequestSubmission extends Component
{
    use LogsExceptions;

    public ServiceRequestDraftForm $form;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

    public bool $showSignatureModal = false;

    /**
     * Events of the pages with the service requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'sign-service-request-request' => 'openSigning',
        'prequalify-service-request-request' => 'prequalify',
        'sync-service-request-request' => 'sync',
    ];

    /**
     * Set the patient whose service requests are signed.
     *
     * @param  int  $personId
     * @return void
     */
    public function mount(int $personId): void
    {
        $this->personId = $personId;
    }

    /**
     * Check the draft with eHealth and open the signature modal.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openSigning(string $uuid): void
    {
        $this->showSignatureModal = $this->isReadyForSigning($uuid);
    }

    /**
     * Check the draft with eHealth and tell the user that it can be issued.
     *
     * @param  string  $uuid
     * @return void
     */
    public function prequalify(string $uuid): void
    {
        $this->showSignatureModal = false;

        if ($this->isReadyForSigning($uuid)) {
            Session::flash('success', __('referrals.prequalify_passed'));
        }
    }

    /**
     * Sign the draft as it is stored and submit it to eHealth. An unsigned activity the draft is based on is signed
     * with the same key and submitted first.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     * @throws ValidationException
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $signingData = $this->form->validate($this->form->signingRules());
        $serviceRequest = $this->findDraft($this->form->uuid);

        if ($serviceRequest === null) {
            $this->showSignatureModal = false;
            Session::flash('error', __('referrals.draft_not_editable'));

            return;
        }

        $this->fillForm($serviceRequest);

        $activity = $this->draftActivity($serviceRequest);

        if (!$this->isSubmittable($activity)) {
            $this->showSignatureModal = false;

            return;
        }

        try {
            $signedContent = $this->signPayload(objectMapper()->map($this->form, EhealthData::class)->toArray(), $signingData);
            $signedActivity = $activity === null
                ? null
                : $this->signPayload(objectMapper()->map($activity, ActivityEhealthData::class)->toArray(), $signingData);
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing service request');

            return;
        }

        $this->showSignatureModal = false;

        if ($activity === null) {
            $this->submit($serviceRequest, $signedContent);
        } else {
            $this->submitWithActivity($serviceRequest, $signedContent, $activity, $signedActivity);
        }
    }

    /**
     * Store the service request as eHealth keeps it, which also finishes the submission eHealth has processed.
     *
     * @param  string  $uuid
     * @return void
     */
    public function sync(string $uuid): void
    {
        $serviceRequest = $this->issuedServiceRequests()->whereUuid($uuid)->with('person')->first();

        if ($serviceRequest === null) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $synced = $this->syncFromEHealth($serviceRequest);

        if ($synced !== null) {
            Session::flash('success', __('referrals.synced', ['status' => ServiceRequestStatus::labelFor($synced->status)]));
        }

        $this->dispatch('service-request-updated');
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request-request.service-request-request-submission');
    }

    /**
     * Service requests of the patient issued by the current legal entity.
     *
     * @return Builder<ServiceRequestRequest>
     */
    protected function issuedServiceRequests(): Builder
    {
        return ServiceRequestRequest::forPerson($this->personId)->issuedByLegalEntity(legalEntity());
    }

    /**
     * Draft of the patient that can still be signed, null when there is no such draft.
     *
     * @param  string  $uuid
     * @return ServiceRequestRequest|null
     */
    protected function findDraft(string $uuid): ?ServiceRequestRequest
    {
        $serviceRequest = $this->issuedServiceRequests()->whereUuid($uuid)->with('person')->first();

        return $serviceRequest?->isEditableRequest() ? $serviceRequest : null;
    }

    /**
     * Fill the form with the stored draft, keeping the selected signature provider.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function fillForm(ServiceRequestRequest $serviceRequest): void
    {
        $this->form->fill(objectMapper()->map($serviceRequest, DraftFormData::class));
    }

    /**
     * Unsigned care plan activity the draft was stored along with, null when the draft is based on no such activity.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return CarePlanActivity|null
     */
    protected function draftActivity(ServiceRequestRequest $serviceRequest): ?CarePlanActivity
    {
        $activity = $serviceRequest->carePlanActivity(legalEntity()->id);

        return $activity?->isDraft() ? $activity->loadMissing(CarePlanActivityRepository::FHIR_RELATIONS) : null;
    }

    /**
     * Whether the draft is complete and eHealth allows to issue it, flashing the reason when it is not.
     *
     * @param  string  $uuid
     * @return bool
     */
    protected function isReadyForSigning(string $uuid): bool
    {
        $serviceRequest = $this->findDraft($uuid);

        if ($serviceRequest === null) {
            Session::flash('error', __('referrals.draft_not_editable'));

            return false;
        }

        $this->fillForm($serviceRequest);
        $activity = $this->draftActivity($serviceRequest);
        $isReady = $this->isSubmittable($activity) && $this->isQualified($activity);

        if ($isReady) {
            $this->resetValidation();
        }

        return $isReady;
    }

    /**
     * Sign the payload with the key the user has given.
     *
     * @param  array  $payload
     * @param  array{knedp: string, keyContainer: string, password: string}  $signingData
     * @return string
     * @throws SignatureException
     */
    protected function signPayload(array $payload, array $signingData): string
    {
        return signatureService()->signData(
            $payload,
            $signingData['knedp'],
            $signingData['keyContainer'],
            $signingData['password'],
            Auth::user()->party->taxId,
        );
    }

    /**
     * Validate the stored draft, flashing the first error; the user corrects it on the page of the draft.
     * An activity signed along with it has to request the same and to belong to a care plan the user can still change.
     *
     * @param  CarePlanActivity|null  $activity
     * @return bool
     */
    protected function isSubmittable(?CarePlanActivity $activity): bool
    {
        if ($activity !== null && !$this->isCarePlanWritable($activity)) {
            Session::flash('error', __('referrals.care_plan_not_writable'));

            return false;
        }

        $rules = $this->form->rulesForSubmission();

        if ($activity !== null) {
            $rules = [...$rules, ...$this->form->rulesForActivity($activity)];

            if ($activity->plannedQuantity() !== null) {
                $rules['quantity'][] = 'max:' . $activity->plannedQuantity();
            }
        }

        try {
            $this->form->validateWithPeriod($rules);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return false;
        }

        return true;
    }

    /**
     * Whether the user can still add the activity to its care plan.
     *
     * @param  CarePlanActivity  $activity
     * @return bool
     */
    protected function isCarePlanWritable(CarePlanActivity $activity): bool
    {
        return CarePlan::whereKey($activity->carePlanId)
            ->openForActivities()
            ->writableFor(Auth::user(), legalEntity())
            ->exists();
    }

    /**
     * Check with eHealth that the medical program covers the service request, or the activity signed along with it:
     * eHealth cannot check a service request based on an activity it does not have yet.
     * Without a program, a transfer is still checked along with its division and a service request based on a signed
     * activity is checked along with its care plan.
     *
     * @param  CarePlanActivity|null  $activity
     * @return bool
     */
    protected function isQualified(?CarePlanActivity $activity): bool
    {
        $isCheckedWithoutProgram = $activity === null && ($this->form->isTransferOfCare() || $this->form->basedOn !== []);

        if ($this->form->programId === '' && !$isCheckedWithoutProgram) {
            return true;
        }

        try {
            $programs = $activity === null ? $this->qualifyServiceRequest() : $this->qualifyActivity($activity);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while prequalifying a service request');

            return false;
        } catch (ValidationException $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Prequalification of a service request is not valid',
                __('referrals.messages.operation_failed'),
            );

            return false;
        }

        $rejectedProgram = $programs->first(
            static fn(ProgramQualificationDetails $details): bool
                => $details->get('status') === ProgramQualificationStatus::INVALID->value,
        );

        if ($rejectedProgram !== null) {
            Session::flash('error', $rejectedProgram->get('rejection_reason') ?? __('care-plan.referral_prequalify_failed'));
        }

        return $rejectedProgram === null;
    }

    /**
     * Results of checking the medical program of the service request.
     *
     * @return ProgramQualificationGetMany
     * @throws EHealthException|EHealthConnectionException|ValidationException
     */
    protected function qualifyServiceRequest(): ProgramQualificationGetMany
    {
        $payload = objectMapper()->map($this->form, EhealthData::class)->toArray();

        return EHealth::serviceRequest()->prequalify($this->form->patientUuid, [
            'service_request' => Arr::except($payload, ['id', 'program']),
            'programs' => isset($payload['program']) ? [$payload['program']] : [],
        ])->validate();
    }

    /**
     * Results of checking the medical program of the activity.
     *
     * @param  CarePlanActivity  $activity
     * @return ProgramQualificationGetMany
     * @throws EHealthException|EHealthConnectionException|ValidationException
     */
    protected function qualifyActivity(CarePlanActivity $activity): ProgramQualificationGetMany
    {
        $payload = objectMapper()->map($activity, ActivityEhealthData::class)->toArray();

        return EHealth::carePlanActivity()->prequalify($this->form->patientUuid, $activity->carePlan->uuid, [
            'activity' => Arr::except($payload, ['id', 'detail.program']),
            'programs' => [$payload['detail']['program']],
        ])->validate();
    }

    /**
     * Submit the signed activity. The signed service request is kept encrypted and is sent by the queue as soon as
     * eHealth has created the activity; it stays a draft when the activity is not created.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @param  string  $signedContent
     * @param  CarePlanActivity  $activity
     * @param  string  $signedActivity
     * @return void
     */
    protected function submitWithActivity(
        ServiceRequestRequest $serviceRequest,
        string $signedContent,
        CarePlanActivity $activity,
        string $signedActivity,
    ): void {
        $requestLink = null;

        try {
            $requestLink = Repository::serviceRequest()->beginSubmission(
                $serviceRequest,
                ['status' => ServiceRequestStatus::ACTIVE->value],
                operationContext: ['signedContent' => Crypt::encryptString($signedContent)],
            );

            if ($requestLink === null) {
                Session::flash('warning', __('care-plan.submission_pending'));

                return;
            }

            RemoteEHealthLinksProcessing::submitOperation(
                $activity,
                ['status' => CarePlanActivity::STATUS_SCHEDULED],
                fn(): EHealthResponse => EHealth::carePlanActivity()->create($this->form->patientUuid, $activity->carePlan->uuid, [
                    'signed_data' => $signedActivity,
                    'signed_data_encoding' => 'base64',
                ]),
                operationContext: ['requestLinkId' => $requestLink->id],
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $this->cancelSubmission($requestLink);
            $exception->handle('Error while creating a care plan activity with a service request');

            return;
        } catch (ValidationException $exception) {
            $this->cancelSubmission($requestLink);
            Session::flash('warning', $exception->validator->errors()->first());

            return;
        } catch (Throwable $exception) {
            $this->cancelSubmission($requestLink);
            $this->handleDatabaseErrors($exception, 'Submitted care plan activity is not stored', __('referrals.messages.operation_failed'));

            return;
        }

        $activityLink = $activity->ehealthLinks()->latest('id')->first();

        if ($activityLink->status === JobStatus::PENDING->value && $activityLink->href === null) {
            $this->cancelSubmission($requestLink);
        } else {
            Session::flash('info', __('referrals.submission_with_activity_pending'));
        }

        $this->dispatch('service-request-updated');
    }

    /**
     * Leave the service request a draft, since the activity it is based on is not created.
     *
     * @param  EhealthLink|null  $requestLink
     * @return void
     */
    protected function cancelSubmission(?EhealthLink $requestLink): void
    {
        if ($requestLink !== null) {
            RemoteEHealthLinksProcessing::finishRequestSubmission($requestLink, [
                'status' => JobStatus::FAILED->value,
                'error' => ['message' => __('referrals.activity_not_created')],
            ]);
        }
    }

    /**
     * Submit the signed draft and tell the user the result. eHealth either creates the service request at once
     * or processes it with a job, which is followed until it is finished. A service request eHealth already has
     * is stored as eHealth keeps it. The care plan activity the created service request is based on gets in progress.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @param  string  $signedContent
     * @return void
     */
    protected function submit(ServiceRequestRequest $serviceRequest, string $signedContent): void
    {
        try {
            $response = RemoteEHealthLinksProcessing::submitOperation(
                $serviceRequest,
                ['status' => ServiceRequestStatus::ACTIVE->value],
                fn(): EHealthResponse => EHealth::serviceRequest()->createSigned($this->form->patientUuid, [
                    'signed_data' => $signedContent,
                    'signed_data_encoding' => 'base64',
                ]),
            );
        } catch (EHealthValidationException $exception) {
            if ($exception->isDuplicateReferralError()) {
                $this->sync($serviceRequest->uuid);
                $this->startRelatedActivity($serviceRequest);
            } else {
                $exception->handle('Error while creating a service request');
            }

            return;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating a service request');

            return;
        } catch (ValidationException $exception) {
            Session::flash('warning', $exception->validator->errors()->first());

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Submitted service request is not stored', __('referrals.messages.operation_failed'));

            return;
        }

        $this->dispatch('service-request-updated');

        if ($response === null) {
            Session::flash('info', __('referrals.submission_pending'));

            return;
        }

        $this->startRelatedActivity($serviceRequest);

        $number = $serviceRequest->refresh()->requestNumber ?? $this->syncFromEHealth($serviceRequest)?->requestNumber;

        Session::flash('success', $number === null
            ? __('referrals.submission_created_without_number')
            : __('referrals.submission_created', ['number' => $number]));
    }

    /**
     * Mark the care plan activity the service request is based on as in progress.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function startRelatedActivity(ServiceRequestRequest $serviceRequest): void
    {
        $serviceRequest->carePlanActivity(legalEntity()->id)?->markInProgress();
    }

    /**
     * Store the service request as eHealth keeps it, null when eHealth does not return it.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return ServiceRequestRequest|null
     */
    protected function syncFromEHealth(ServiceRequestRequest $serviceRequest): ?ServiceRequestRequest
    {
        try {
            $details = EHealth::serviceRequest()->getById($serviceRequest->person->uuid, $serviceRequest->uuid)->validate();

            return Repository::serviceRequest()->sync($details, $serviceRequest->person);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a service request', __('referrals.submission_refresh_failed'));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Service request returned by eHealth is not stored',
                __('referrals.submission_refresh_failed'),
            );
        }

        return null;
    }
}
