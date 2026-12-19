<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Dto\ServiceRequest\Ehealth as EhealthData;
use App\Dto\ServiceRequest\Model as ServiceRequestData;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\Concerns\SubmitsClinicalOperations;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Edits a draft of a service request issued in an encounter, signs it and follows its creation in eHealth.
 * A service request that is no longer a draft is shown read only.
 */
class EncounterServiceRequestRequestEdit extends EncounterServiceRequestRequestComponent
{
    use SubmitsClinicalOperations;

    /**
     * Prefix of the session key set for a draft which has to be signed as soon as its page is opened.
     */
    public const string SIGNING_SESSION_KEY = 'service_request_request_signing.';

    /**
     * Local ID of the service request.
     *
     * @var int
     */
    #[Locked]
    public int $serviceRequestId;

    /**
     * Whether the service request is no longer a draft.
     *
     * @var bool
     */
    #[Locked]
    public bool $isReadonly = false;

    /**
     * Whether eHealth has not answered yet if the signed service request is created.
     *
     * @var bool
     */
    #[Locked]
    public bool $isSubmissionPending = false;

    /**
     * Whether the signing has to start once the page is loaded.
     *
     * @var bool
     */
    #[Locked]
    public bool $isSigningRequested = false;

    /**
     * Status and number of the service request, shown when it is read only.
     *
     * @var string
     */
    #[Locked]
    public string $summary = '';

    /**
     * Bind the service request being edited.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  Encounter|null  $encounter
     * @param  int|null  $referral  Local ID of the service request
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?Encounter $encounter = null,
        ?int $referral = null
    ): void {
        $this->serviceRequestId = $referral;

        parent::mount($legalEntity, $person, $preperson, $encounter);
    }

    /**
     * Fill the form with the stored service request.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        parent::initializeComponent();

        $serviceRequest = $this->serviceRequest();

        $this->form->fill(objectMapper()->map($serviceRequest, DraftFormData::class));
        $this->selectedService = $this->requestedService();

        $status = ServiceRequestStatus::resolve($serviceRequest->status);
        $this->isReadonly = $status !== ServiceRequestStatus::DRAFT;

        if ($this->isReadonly) {
            $this->summary = trim(ServiceRequestStatus::labelFor($serviceRequest->status) . ' ' . $serviceRequest->requestNumber);
        } else {
            $this->loadSubmission($serviceRequest);
            $this->isSigningRequested = Session::pull(self::SIGNING_SESSION_KEY . $serviceRequest->id, false)
                && !$this->isSubmissionPending;
            $this->remindToSign($serviceRequest);
        }
    }

    /**
     * Validate the form and keep the changes of the draft locally.
     *
     * @return void
     */
    public function save(): void
    {
        if ($this->storeDraft() !== null) {
            Session::flash('success', __('referrals.draft_saved'));
        }
    }

    /**
     * Store the draft, check it with the medical program and open the signature modal.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        $this->isSigningRequested = false;

        if ($this->storeDraft() !== null && $this->isQualified()) {
            Session::flash('info', __('referrals.draft_found_for_signing'));
            $this->showSignatureModal = true;
        }
    }

    /**
     * Validate and sign the form, store the draft and submit it to eHealth.
     * The content is signed before the draft is stored, so a wrong key or password changes nothing.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $validated = $this->validateForm([...$this->rulesForStoring(), ...$this->form->signingRules()]);

        if ($validated === null) {
            $this->showSignatureModal = $this->getErrorBag()->hasAny(['form.knedp', 'form.keyContainer', 'form.password']);

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($this->form, EhealthData::class)->toArray(),
                $validated['knedp'],
                $validated['keyContainer'],
                $validated['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing service request');

            return;
        }

        $this->showSignatureModal = false;

        $serviceRequest = $this->storeDraft();

        if ($serviceRequest !== null) {
            $this->submitToEHealth($serviceRequest, $signedContent);
        }
    }

    /**
     * Find out whether eHealth has created the submitted service request.
     *
     * @return void
     */
    public function checkSubmission(): void
    {
        $serviceRequest = $this->serviceRequest();
        $this->loadSubmission($serviceRequest);

        if ($this->isSubmissionPending) {
            $serviceRequest = $this->syncFromEHealth() ?? $serviceRequest;
            $this->isSubmissionPending = Repository::serviceRequest()->hasPendingSubmission($serviceRequest);
        }

        if ($serviceRequest->status === ServiceRequestStatus::ACTIVE->value) {
            $this->finishSigning($serviceRequest);
        }
    }

    /**
     * Service request of the encounter issued by the current legal entity.
     *
     * @return ServiceRequestRequest
     */
    protected function serviceRequest(): ServiceRequestRequest
    {
        return ServiceRequestRequest::forPerson($this->personId)
            ->issuedInEncounter($this->encounterUuid)
            ->issuedByLegalEntity(legalEntity())
            ->findOrFail($this->serviceRequestId);
    }

    /**
     * Store the changes of the draft, null when it has been submitted or is no longer a draft.
     *
     * @return ServiceRequestRequest|null
     */
    protected function storeServiceRequest(): ?ServiceRequestRequest
    {
        $data = objectMapper()->map($this->form, ServiceRequestData::class);

        return Repository::serviceRequest()->withLockedRequest(
            $this->personId,
            $this->serviceRequest()->id,
            fn(ServiceRequestRequest $serviceRequest): ?ServiceRequestRequest => $serviceRequest->isEditableRequest()
                ? Repository::serviceRequest()->save($data, $serviceRequest->fill([
                    'employee_id' => $this->requesterId,
                    'division_id' => $this->divisionId,
                ]))
                : null,
        );
    }

    /**
     * Check with eHealth that the medical program covers the service request.
     * A transfer is checked even without a program, since eHealth checks the division along with it.
     *
     * @return bool
     */
    protected function isQualified(): bool
    {
        if ($this->form->programId === '' && !$this->form->isTransferOfCare()) {
            return true;
        }

        $payload = objectMapper()->map($this->form, EhealthData::class)->toArray();

        try {
            $programs = EHealth::serviceRequest()->prequalify($this->uuid, [
                'service_request' => Arr::except($payload, ['id', 'program']),
                'programs' => isset($payload['program']) ? [$payload['program']] : [],
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while prequalifying a service request');

            return false;
        } catch (Throwable $exception) {
            $this->handleOperationErrors($exception, 'Service request is not prequalified');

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
     * Submit the stored draft to eHealth with its signed content. eHealth either creates the service request at once
     * or processes it with a job, which is followed until it is finished.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @param  string  $signedContent
     * @return void
     */
    protected function submitToEHealth(ServiceRequestRequest $serviceRequest, string $signedContent): void
    {
        $isCreated = false;

        try {
            $isCreated = $this->submitClinicalOperation(
                $serviceRequest,
                ['status' => ServiceRequestStatus::ACTIVE->value],
                fn() => EHealth::serviceRequest()->createSigned($this->uuid, [
                    'signed_data' => $signedContent,
                    'signed_data_encoding' => 'base64',
                ]),
            ) !== null;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while creating a service request');
        } catch (Throwable $exception) {
            $this->handleOperationErrors($exception, 'Service request is not created');
        }

        if ($isCreated) {
            $this->finishSigning($serviceRequest->refresh());
        } else {
            $this->isSubmissionPending = Repository::serviceRequest()->hasPendingSubmission($serviceRequest);
        }
    }

    /**
     * Show the number of the created service request and get back to the encounter.
     * The number is requested when the result of the submission does not have it.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function finishSigning(ServiceRequestRequest $serviceRequest): void
    {
        $number = $serviceRequest->requestNumber ?? $this->syncFromEHealth()?->requestNumber;

        Session::flash('success', $number === null
            ? __('referrals.submission_created_without_number')
            : __('referrals.submission_created', ['number' => $number]));

        $this->returnToEncounter();
    }

    /**
     * Store the service request as eHealth keeps it, null when eHealth does not return it.
     *
     * @return ServiceRequestRequest|null
     */
    protected function syncFromEHealth(): ?ServiceRequestRequest
    {
        try {
            $details = EHealth::serviceRequest()->getById($this->uuid, $this->form->uuid)->validate();

            return Repository::serviceRequest()->sync($details, $this->patient());
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a submitted service request', __('referrals.submission_refresh_failed'));
        } catch (Throwable $exception) {
            $this->handleOperationErrors(
                $exception,
                'Submitted service request is not synced',
                __('referrals.submission_refresh_failed'),
            );
        }

        return null;
    }

    /**
     * Load the state of the last submission, flashing the reason when eHealth has rejected it.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function loadSubmission(ServiceRequestRequest $serviceRequest): void
    {
        $submission = Repository::serviceRequest()->submissionState($serviceRequest);
        $this->isSubmissionPending = $submission['status'] === JobStatus::PENDING->value;

        if ($submission['status'] === JobStatus::FAILED->value) {
            Session::flash('error', $submission['error'] ?? __('referrals.submission_failed'));
        }
    }

    /**
     * Tell the user what is left to do with the draft, unless there is another message or the signing starts by itself.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function remindToSign(ServiceRequestRequest $serviceRequest): void
    {
        if ($this->isSigningRequested || $this->isSubmissionPending || Session::hasAny(['success', 'info', 'error', 'warning'])) {
            return;
        }

        if ($serviceRequest->startedAt?->isPast()) {
            Session::flash('warning', __('referrals.draft_start_in_past', [
                'start' => $serviceRequest->startedAt->format(config('app.date_format') . ' H:i'),
            ]));
        } else {
            Session::flash('info', __('referrals.draft_found_for_signing'));
        }
    }

    /**
     * Requested service from the catalog; a service that is no longer there is shown by its UUID.
     *
     * @return array{id: string, code: string, name: string, type: string}
     */
    protected function requestedService(): array
    {
        return dictionary()->services()->flattened()->firstWhere('id', $this->form->serviceId) ?? [
            'id' => $this->form->serviceId,
            'code' => $this->form->serviceId,
            'name' => __('encounters.service'),
            'type' => $this->form->serviceType,
        ];
    }
}
