<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityCancellationForm;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityCompletionForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Detail an activity is cancelled or completed with, in the format expected by the eHealth API.
 */
#[Map(source: CarePlanActivityCancellationForm::class)]
#[Map(source: CarePlanActivityCompletionForm::class)]
class EhealthStatusDetail
{
    use EhealthMapping;

    #[Map(transform: [self::class, 'statusReason'])]
    public CodeableConceptEhealth $statusReason;

    /**
     * Reason code from the form as a codeable concept.
     *
     * @param  string  $statusReason
     * @param  CarePlanActivityCancellationForm|CarePlanActivityCompletionForm  $form
     * @return CodeableConceptEhealth|null
     */
    public static function statusReason(
        string $statusReason,
        CarePlanActivityCancellationForm|CarePlanActivityCompletionForm $form,
    ): ?CodeableConceptEhealth {
        return CodeableConceptEhealth::map([
            'coding' => [['system' => $form::REASON_DICTIONARY, 'code' => $statusReason]],
        ]);
    }
}
