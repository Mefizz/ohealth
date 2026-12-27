<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest;

use App\Dto\MedicationRequestRequest\DraftForm as DraftFormData;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Enums\Person\MedicationRequestStatus;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Edits a draft of a prescription and hands it over to the signing. A request eHealth already has is shown read only:
 * it can be signed, rejected or turned back into a draft.
 */
class EncounterMedicationRequestRequestEdit extends EncounterMedicationRequestRequestComponent
{
    /**
     * Prefix of the session key set for a draft which has to be signed as soon as its page is opened.
     */
    public const string SIGNING_SESSION_KEY = 'medication_request_request_signing.';

    /**
     * Local ID of the request.
     *
     * @var int
     */
    #[Locked]
    public int $medicationRequestId;

    /**
     * Whether the request is no longer a draft.
     *
     * @var bool
     */
    #[Locked]
    public bool $isReadonly = false;

    /**
     * Whether eHealth has the request and waits for it to be signed.
     *
     * @var bool
     */
    #[Locked]
    public bool $isAwaitingSignature = false;

    /**
     * Whether eHealth has created the prescription.
     *
     * @var bool
     */
    #[Locked]
    public bool $isIssued = false;

    /**
     * Whether the signing has to start once the page is loaded.
     *
     * @var bool
     */
    #[Locked]
    public bool $isSigningRequested = false;

    /**
     * Status and number of the request, shown when it is read only.
     *
     * @var string
     */
    #[Locked]
    public string $summary = '';

    /**
     * Bind the request being edited.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  Encounter|null  $encounter
     * @param  int|null  $medicationRequest  Local ID of the request
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?Encounter $encounter = null,
        ?int $medicationRequest = null,
    ): void {
        $this->medicationRequestId = $medicationRequest;

        parent::mount($legalEntity, $person, $preperson, $encounter);
    }

    /**
     * Fill the form with the stored request.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        $this->loadRequest();

        parent::initializeComponent();

        $this->isSigningRequested = Session::pull(self::SIGNING_SESSION_KEY . $this->medicationRequestId, false) && !$this->isReadonly;
    }

    /**
     * Fill the form and the state of the page from the stored request, which the signing changes.
     *
     * @return void
     */
    #[On('medication-request-updated')]
    public function loadRequest(): void
    {
        $request = $this->medicationRequest();

        $this->form->fill(objectMapper()->map($request, DraftFormData::class));
        $this->isReadonly = !$request->isDraft();
        $this->isAwaitingSignature = $request->isAwaitingSignature();
        $this->isIssued = $request->prescriptionUuid() !== null;
        $this->summary = trim(MedicationRequestStatus::labelFor($request->status) . ' ' . $request->requestNumber);
    }

    /**
     * Start the signing of a draft that has just been created, or load the medication of a draft being edited.
     *
     * @return void
     */
    public function loadPage(): void
    {
        if ($this->isSigningRequested) {
            $this->prepareSignature();
        } elseif (!$this->isReadonly) {
            $this->loadMedication();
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
            Session::flash('success', __('medication-requests.draft_saved'));
        }
    }

    /**
     * Store the draft and hand it over to the signing. A request eHealth already has is signed as it is.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        $this->isSigningRequested = false;

        if ($this->isAwaitingSignature || $this->storeDraft() !== null) {
            $this->dispatch('sign-medication-request-request', uuid: $this->form->uuid);
        }
    }

    /**
     * Store the draft and check with eHealth that it can be issued, without creating it there.
     *
     * @return void
     */
    public function prequalify(): void
    {
        if ($this->storeDraft() !== null) {
            $this->dispatch('prequalify-medication-request-request', uuid: $this->form->uuid);
        }
    }

    /**
     * Delete the local draft and get back to the encounter.
     *
     * @return void
     */
    public function deleteDraft(): void
    {
        $request = $this->medicationRequest();

        if (!$request->isDraft()) {
            Session::flash('error', __('medication-requests.draft_not_editable'));

            return;
        }

        try {
            Repository::medicationRequest()->delete($request);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to delete medication request draft');

            return;
        }

        Session::flash('success', __('medication-requests.draft_deleted'));
        $this->returnToEncounter();
    }

    /**
     * Request of the encounter issued by the current legal entity.
     *
     * @return MedicationRequestRequest
     */
    protected function medicationRequest(): MedicationRequestRequest
    {
        return MedicationRequestRequest::forPerson($this->personId)
            ->onlyRequests()
            ->issuedInEncounter($this->encounterUuid)
            ->issuedByLegalEntity(legalEntity())
            ->findOrFail($this->medicationRequestId);
    }

    /**
     * Store the changes of the draft, null when eHealth already has it.
     *
     * @return MedicationRequestRequest|null
     */
    protected function storeMedicationRequest(): ?MedicationRequestRequest
    {
        $request = $this->medicationRequest();

        return $request->isDraft()
            ? Repository::medicationRequest()->save(
                objectMapper()->map($this->form, MedicationRequestData::class),
                $request->fill(['employee_id' => $this->requesterId, 'division_id' => $this->divisionId]),
            )
            : null;
    }
}
