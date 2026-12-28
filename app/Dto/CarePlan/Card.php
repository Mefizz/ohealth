<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Enums\CarePlanStatus;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored care plan mapped to the values shown on its page.
 */
#[Map(source: CarePlan::class)]
class Card
{
    #[Map(source: '[uuid]')]
    public ?string $uuid = null;

    #[Map(source: '[requisition]')]
    public ?string $requisition = null;

    #[Map(source: '[status]', transform: [CarePlanStatus::class, 'fromStored'])]
    public CarePlanStatus $status;

    #[Map(source: '[status]', transform: [CarePlanStatus::class, 'labelFor'])]
    public string $statusLabel;

    #[Map(source: '[title]')]
    public ?string $title = null;

    #[Map(source: '[author?][party?][fullName]')]
    public ?string $authorName = null;

    #[Map(source: '[person?][fullName]')]
    public ?string $patientName = null;

    #[Map(source: '[encounterId]')]
    public ?int $encounterId = null;

    #[Map(source: '[categoryConcept]', transform: [self::class, 'category'])]
    public ?string $category = null;

    #[Map(source: '[careProvisionConditions]')]
    public ?string $termsOfService = null;

    #[Map(source: '[status]', transform: [self::class, 'periodStart'])]
    public ?string $periodStart = null;

    #[Map(source: '[status]', transform: [self::class, 'periodEnd'])]
    public ?string $periodEnd = null;

    #[Map(source: '[status]', transform: [self::class, 'periodLabel'])]
    public string $periodLabel;

    #[Map(source: '[statusReasonConcept]', transform: [self::class, 'conceptLabel'])]
    public ?string $statusReason = null;

    #[Map(source: '[description]')]
    public ?string $description = null;

    #[Map(source: '[note]')]
    public ?string $note = null;

    /**
     * Name of the category. A care plan stored before the category was kept as a concept has only its code.
     *
     * @param  CodeableConcept|null  $category
     * @param  CarePlan  $carePlan
     * @return string|null
     */
    public static function category(?CodeableConcept $category, CarePlan $carePlan): ?string
    {
        return self::conceptLabel($category) ?? $carePlan->category;
    }

    /**
     * Names of the codes of the concept, its text or the first code when the dictionaries have none.
     *
     * @param  CodeableConcept|null  $concept
     * @return string|null
     */
    public static function conceptLabel(?CodeableConcept $concept): ?string
    {
        if ($concept === null) {
            return null;
        }

        $names = $concept->coding
            ->map(static fn(Coding $coding): ?string => $coding->system === null
                ? null
                : dictionary()->basics()->descriptionAt($coding->system, $coding->code, null))
            ->filter()
            ->unique()
            ->implode(', ');

        return $names ?: ($concept->text ?: $concept->coding->first()?->code);
    }

    /**
     * Start date of the care plan.
     *
     * @param  string|null  $status
     * @param  CarePlan  $carePlan
     * @return string|null
     */
    public static function periodStart(?string $status, CarePlan $carePlan): ?string
    {
        return $carePlan->localPeriod()['start']?->format(config('app.date_format'));
    }

    /**
     * End date of the care plan.
     *
     * @param  string|null  $status
     * @param  CarePlan  $carePlan
     * @return string|null
     */
    public static function periodEnd(?string $status, CarePlan $carePlan): ?string
    {
        return $carePlan->localPeriod()['end']?->format(config('app.date_format'));
    }

    /**
     * Start and end of the care plan with their time.
     *
     * @param  string|null  $status
     * @param  CarePlan  $carePlan
     * @return string
     */
    public static function periodLabel(?string $status, CarePlan $carePlan): string
    {
        return implode(' — ', array_map(
            static fn(?CarbonImmutable $moment): string => $moment?->format(config('app.date_format') . ' H:i') ?? __('care-plan.no_end_date'),
            $carePlan->localPeriod(),
        ));
    }
}
