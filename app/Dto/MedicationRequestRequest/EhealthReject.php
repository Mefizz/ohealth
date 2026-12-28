<?php

declare(strict_types=1);

namespace App\Dto\MedicationRequestRequest;

use App\Dto\EhealthMapping;
use App\Livewire\MedicationRequest\Forms\MedicationRequestRejectionForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Fields a prescription is signed with to be rejected, in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: MedicationRequestRejectionForm::class)]
class EhealthReject
{
    use EhealthMapping;

    public string $rejectReasonCode;

    public string $rejectReason;
}
