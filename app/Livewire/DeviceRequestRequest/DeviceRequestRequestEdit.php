<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequestRequest;

use App\Dto\DeviceRequest\DraftForm as DraftFormData;
use App\Dto\DeviceRequest\Model as DeviceRequestData;
use App\Enums\JobStatus;
use App\Enums\Person\DeviceRequestStatus;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Edits a draft of a device request, hands it over to the signing and shows the result of its submission to eHealth.
 */
class DeviceRequestRequestEdit extends EncounterDeviceRequestRequestComponent
{
    /**
     * Prefix of the session key set for a draft which has to be signed as soon as its page is opened.
     */
    public const string SIGNING_SESSION_KEY = 'device_request_request_signing.';

    #[Locked]
    public string $deviceRequestUuid;

    /**
     * Whether the device request can no longer be changed.
     *
     * @var bool
     */
    #[Locked]
    public bool $isReadonly = false;

    /**
     * Whether eHealth has not returned the result of the submission yet.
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
     * Status and number of the device request, shown when it is read only.
     *
     * @var string
     */
    #[Locked]
    public string $summary = '';

    /**
     * Bind the device request being edited along with the encounter it is issued in.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  Encounter|null  $encounter
     * @param  string|null  $deviceRequest  UUID of the device request
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?Encounter $encounter = null,
        ?string $deviceRequest = null,
    ): void {
        abort_if($person === null, 404);

        $this->personId = $person->id;
        $this->deviceRequestUuid = (string) $deviceRequest;
        $encounter = Encounter::wherePersonId($person->id)
            ->whereUuid($this->deviceRequest()->context?->value)
            ->firstOrFail();

        parent::mount($legalEntity, $person, $preperson, $encounter);
    }

    /**
     * Fill the form with the stored device request. The phone number is confirmed again unless the draft has just been
     * created.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        $deviceRequest = $this->deviceRequest();

        abort_if($deviceRequest->requestPayload === null, 404);

        $this->form->fill(objectMapper()->map($deviceRequest, DraftFormData::class));

        parent::initializeComponent();

        $this->loadState($deviceRequest);
        $this->isSigningRequested = Session::pull(self::SIGNING_SESSION_KEY . $deviceRequest->id, false) && !$this->isReadonly;

        if (!$this->isSigningRequested && !$this->isReadonly) {
            $this->form->confirmedPhone = '';
        }
    }

    /**
     * Start the signing of a draft that has just been created, or load the device of a draft being edited.
     *
     * @return void
     */
    public function loadPage(): void
    {
        if ($this->isSigningRequested) {
            $this->prepareSignature();
        } elseif (!$this->isReadonly) {
            $this->loadDevice();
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
            Session::flash('success', __('device-requests.messages.draft_saved'));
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
            $this->dispatch('sign-device-request-request', uuid: $this->form->uuid);
        }
    }

    /**
     * Store the draft and check with eHealth that it can be issued, without signing it.
     *
     * @return void
     */
    public function prequalify(): void
    {
        if ($this->storeDraft() !== null) {
            $this->dispatch('prequalify-device-request-request', uuid: $this->form->uuid);
        }
    }

    /**
     * Load the result of the submission and tell the user about it.
     *
     * @return void
     */
    #[On('device-request-updated')]
    public function checkSubmission(): void
    {
        $wasPending = $this->isSubmissionPending;
        $deviceRequest = $this->deviceRequest();

        $this->loadState($deviceRequest);

        if ($wasPending && $deviceRequest->status === DeviceRequestStatus::ACTIVE->value) {
            Session::flash('success', $deviceRequest->creationMessage());
        }
    }

    /**
     * Delete the local draft and get back to the encounter.
     *
     * @return void
     */
    public function deleteDraft(): void
    {
        $deviceRequest = $this->deviceRequest();

        if (!$deviceRequest->isEditableRequest()) {
            Session::flash('error', __('device-requests.draft_not_editable'));

            return;
        }

        try {
            Repository::deviceRequest()->delete($deviceRequest);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to delete device request draft');

            return;
        }

        Session::flash('success', __('device-requests.draft_deleted'));
        $this->returnToEncounter();
    }

    /**
     * Device request of the patient issued by the current legal entity.
     *
     * @return DeviceRequestRequest
     */
    protected function deviceRequest(): DeviceRequestRequest
    {
        return DeviceRequestRequest::forPerson($this->personId)
            ->issuedByLegalEntity(legalEntity())
            ->with(['person', 'employee.legalEntity', 'context'])
            ->whereUuid($this->deviceRequestUuid)
            ->firstOrFail();
    }

    /**
     * Load the state of the device request, flashing the reason when eHealth has rejected its submission.
     *
     * @param  DeviceRequestRequest  $deviceRequest
     * @return void
     */
    protected function loadState(DeviceRequestRequest $deviceRequest): void
    {
        $isDraft = DeviceRequestStatus::resolve($deviceRequest->status) === DeviceRequestStatus::DRAFT;
        $submission = Repository::deviceRequest()->submissionState($deviceRequest);

        $this->isSubmissionPending = $isDraft && $submission['status'] === JobStatus::PENDING->value;
        $this->isReadonly = !$isDraft || $this->isSubmissionPending;
        $this->summary = $isDraft
            ? ''
            : trim(DeviceRequestStatus::labelFor($deviceRequest->status) . ' ' . $deviceRequest->requestNumber);

        if ($isDraft && $submission['status'] === JobStatus::FAILED->value) {
            Session::flash('error', $submission['error'] ?? __('device-requests.submission_failed'));
        }
    }

    /**
     * Store the changes of the draft, null when it has been submitted or is no longer a draft.
     *
     * @return DeviceRequestRequest|null
     */
    protected function storeDeviceRequest(): ?DeviceRequestRequest
    {
        $data = objectMapper()->map($this->form, DeviceRequestData::class);

        return Repository::deviceRequest()->withLockedRequest(
            $this->personId,
            $this->deviceRequest()->id,
            fn(DeviceRequestRequest $deviceRequest): ?DeviceRequestRequest => $deviceRequest->isEditableRequest()
                ? Repository::deviceRequest()->save($data, $deviceRequest->fill([
                    'employee_id' => $this->requesterId,
                    'division_id' => $this->divisionId,
                ]))
                : null,
        );
    }
}
