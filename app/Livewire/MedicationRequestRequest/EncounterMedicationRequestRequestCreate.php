<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest;

use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

/**
 * Creates a draft of a prescription issued in a finished encounter of the patient.
 */
class EncounterMedicationRequestRequestCreate extends EncounterMedicationRequestRequestComponent
{
    /**
     * Fill the form from the encounter with a course that starts today.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        parent::initializeComponent();

        $this->form->uuid = Str::uuid()->toString();
        $this->form->startedAt = CarbonImmutable::today(config('app.timezone'))->format(config('app.date_format'));
        $this->form->fillCourseEnd();
        $this->form->informWith = $this->authMethods[0]['uuid'] ?? '';
    }

    /**
     * Validate the form, keep the request as a local draft and open its page.
     *
     * @return void
     */
    public function save(): void
    {
        $request = $this->storeDraft();

        if ($request !== null) {
            $this->openDraft($request);
        }
    }

    /**
     * Store the draft and open its page, which goes on with the signing.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        $request = $this->storeDraft();

        if ($request !== null) {
            Session::flash(EncounterMedicationRequestRequestEdit::SIGNING_SESSION_KEY . $request->id, true);
            $this->openDraft($request);
        }
    }

    /**
     * Store the request mapped from the form as a new draft of the patient.
     *
     * @return MedicationRequestRequest
     */
    protected function storeMedicationRequest(): MedicationRequestRequest
    {
        return Repository::medicationRequest()->save(
            objectMapper()->map($this->form, MedicationRequestData::class),
            new MedicationRequestRequest([
                'person_id' => $this->personId,
                'employee_id' => $this->requesterId,
                'division_id' => $this->divisionId,
            ]),
        );
    }

    /**
     * Open the page of the stored draft.
     *
     * @param  MedicationRequestRequest  $request
     * @return void
     */
    protected function openDraft(MedicationRequestRequest $request): void
    {
        Session::flash('success', __('medication-requests.draft_saved'));

        $this->redirectRoute('persons.encounters.eprescriptions.edit', [
            'legalEntity' => $this->legalEntityId,
            'person' => $this->personId,
            'encounter' => $this->encounterId,
            'medicationRequest' => $request->id,
        ], navigate: true);
    }
}
