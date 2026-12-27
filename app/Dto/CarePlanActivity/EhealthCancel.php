<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\EhealthMapping;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityCancellationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Fields an activity is cancelled with, in the format expected by the eHealth API.
 */
#[Map(source: CarePlanActivityCancellationForm::class)]
class EhealthCancel
{
    use EhealthMapping;

    #[Map(source: 'statusReason', transform: [self::class, 'detail'])]
    public EhealthStatusDetail $detail;

    /**
     * Changed part of the detail of the activity.
     *
     * @param  string  $statusReason
     * @param  CarePlanActivityCancellationForm  $form
     * @return EhealthStatusDetail
     */
    public static function detail(string $statusReason, CarePlanActivityCancellationForm $form): EhealthStatusDetail
    {
        return objectMapper()->map($form, EhealthStatusDetail::class);
    }
}
