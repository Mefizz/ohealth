<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use Livewire\Attributes\Locked;

/**
 * Creates a draft of a service request from the patient page, where the user chooses the encounter it is issued in.
 */
class PatientServiceRequestRequestCreate extends EncounterServiceRequestRequestCreate
{
    /**
     * Whether the page shows the interactive preview instead of the form.
     *
     * @var bool
     */
    #[Locked]
    public bool $referralPrototypeUi = false;

    /**
     * The encounter is chosen on the page.
     *
     * @return bool
     */
    protected function isEncounterOptional(): bool
    {
        return true;
    }
}
