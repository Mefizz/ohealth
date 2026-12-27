<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityCompletionForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Fields an activity is completed with, in the format expected by the eHealth API.
 */
#[Map(source: CarePlanActivityCompletionForm::class)]
class EhealthComplete
{
    use EhealthMapping;

    #[Map(source: 'statusReason', transform: [self::class, 'detail'])]
    public EhealthStatusDetail $detail;

    /**
     * @var list<CodeableConceptEhealth>
     */
    #[Map(source: 'outcome', transform: [self::class, 'outcomes'])]
    public array $outcomeCodeableConcept;

    /**
     * Changed part of the detail of the activity.
     *
     * @param  string  $statusReason
     * @param  CarePlanActivityCompletionForm  $form
     * @return EhealthStatusDetail
     */
    public static function detail(string $statusReason, CarePlanActivityCompletionForm $form): EhealthStatusDetail
    {
        return objectMapper()->map($form, EhealthStatusDetail::class);
    }

    /**
     * Outcome code from the form as a list of codeable concepts.
     *
     * @param  string  $outcome
     * @return list<CodeableConceptEhealth>
     */
    public static function outcomes(string $outcome): array
    {
        return array_filter([CodeableConceptEhealth::map([
            'coding' => [['system' => CarePlanActivityCompletionForm::OUTCOME_DICTIONARY, 'code' => $outcome]],
        ])]);
    }
}
