<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Livewire\CarePlan\Forms\CarePlanCancellationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Fields a care plan is cancelled with, in the format expected by the eHealth API.
 */
#[Map(source: CarePlanCancellationForm::class)]
class EhealthCancel
{
    use EhealthMapping;

    #[Map(transform: [self::class, 'statusReason'])]
    public CodeableConceptEhealth $statusReason;

    /**
     * Reason code from the form as a codeable concept.
     *
     * @param  string  $statusReason
     * @return CodeableConceptEhealth|null
     */
    public static function statusReason(string $statusReason): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::map([
            'coding' => [['system' => CarePlanCancellationForm::REASON_DICTIONARY, 'code' => $statusReason]],
        ]);
    }
}
