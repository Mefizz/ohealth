<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest;

use Livewire\Attributes\Computed;

/**
 * Creates a draft of a prescription from the patient page, where the user chooses the encounter it is issued in.
 */
class PatientMedicationRequestRequestCreate extends EncounterMedicationRequestRequestCreate
{
    /**
     * The encounter is chosen on the page.
     *
     * @return bool
     */
    protected function isEncounterOptional(): bool
    {
        return true;
    }

    /**
     * Page the user gets back to: the encounter once it is chosen, the prescriptions of the patient before that.
     *
     * @return string
     */
    #[Computed]
    public function encounterUrl(): string
    {
        return $this->encounterId === null
            ? route('persons.medication-requests', ['legalEntity' => $this->legalEntityId, 'person' => $this->personId])
            : parent::encounterUrl();
    }
}
