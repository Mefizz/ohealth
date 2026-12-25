<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Dto\ServiceRequest\Model as ServiceRequestData;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Edits a draft of a service request issued in an encounter and hands it over to the signing, then gets back to the
 * encounter once eHealth has created the service request.
 * A service request that is no longer a draft is shown read only.
 */
class EncounterServiceRequestRequestEdit extends EncounterServiceRequestRequestComponent
{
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
        $serviceRequest = $this->serviceRequest();

        $this->form->fill(objectMapper()->map($serviceRequest, DraftFormData::class));
        parent::initializeComponent();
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
     * Store the draft and hand it over to the signing.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        $this->isSigningRequested = false;

        if ($this->storeDraft() !== null) {
            $this->dispatch('sign-service-request-request', uuid: $this->form->uuid);
        }
    }

    /**
     * Load the result of the submission and get back to the encounter once eHealth has created the service request.
     *
     * @return void
     */
    #[On('service-request-updated')]
    public function checkSubmission(): void
    {
        $serviceRequest = $this->serviceRequest();
        $this->loadSubmission($serviceRequest);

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
     * Show the number of the created service request and get back to the encounter.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @return void
     */
    protected function finishSigning(ServiceRequestRequest $serviceRequest): void
    {
        Session::flash('success', $serviceRequest->requestNumber === null
            ? __('referrals.submission_created_without_number')
            : __('referrals.submission_created', ['number' => $serviceRequest->requestNumber]));

        $this->returnToEncounter();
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
