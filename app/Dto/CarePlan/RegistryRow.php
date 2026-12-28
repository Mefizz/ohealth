<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Models\CarePlan;
use Carbon\CarbonInterface;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored care plan mapped to the values shown in the list of the patient.
 */
#[Map(source: CarePlan::class)]
class RegistryRow
{
    #[Map(source: '[id]')]
    public int $id;

    #[Map(source: '[id]', transform: [self::class, 'title'])]
    public string $title;

    #[Map(source: '[status]')]
    public ?string $status = null;

    #[Map(source: '[id]', transform: [self::class, 'requiresFhirImport'])]
    public bool $requiresFhirImport;

    #[Map(source: '[createdAt]', transform: [self::class, 'date'])]
    public string $createdAt;

    #[Map(source: '[id]', transform: [self::class, 'periodStart'])]
    public string $periodStart;

    #[Map(source: '[id]', transform: [self::class, 'periodEnd'])]
    public string $periodEnd;

    #[Map(source: '[authorName]')]
    public string $authorName;

    #[Map(source: '[careProvisionConditions]')]
    public ?string $careProvisionConditions = null;

    #[Map(source: '[medicalCondition]')]
    public ?string $medicalCondition = null;

    #[Map(source: '[description]')]
    public ?string $extendedDescription = null;

    #[Map(source: '[context]')]
    public ?string $additionalInfo = null;

    #[Map(source: '[note]')]
    public ?string $notes = null;

    #[Map(source: '[uuid]')]
    public ?string $ehealthId = null;

    #[Map(source: '[id]', transform: [self::class, 'episodeUuid'])]
    public string $episodeUuid;

    /**
     * Title of the care plan, its public number when the title is not readable.
     *
     * @param  int  $id
     * @param  CarePlan  $carePlan
     * @return string
     */
    public static function title(int $id, CarePlan $carePlan): string
    {
        return $carePlan->displayTitle();
    }

    /**
     * Whether the details of the care plan have to be loaded from eHealth.
     *
     * @param  int  $id
     * @param  CarePlan  $carePlan
     * @return bool
     */
    public static function requiresFhirImport(int $id, CarePlan $carePlan): bool
    {
        return $carePlan->requiresFhirImport();
    }

    /**
     * Start date of the care plan.
     *
     * @param  int  $id
     * @param  CarePlan  $carePlan
     * @return string
     */
    public static function periodStart(int $id, CarePlan $carePlan): string
    {
        return self::date($carePlan->localPeriod()['start']);
    }

    /**
     * End date of the care plan.
     *
     * @param  int  $id
     * @param  CarePlan  $carePlan
     * @return string
     */
    public static function periodEnd(int $id, CarePlan $carePlan): string
    {
        return self::date($carePlan->localPeriod()['end']);
    }

    /**
     * UUID of the episode the care plan was created in, a dash when it is not stored.
     *
     * @param  int  $id
     * @param  CarePlan  $carePlan
     * @return string
     */
    public static function episodeUuid(int $id, CarePlan $carePlan): string
    {
        return $carePlan->episodeUuid() ?? '-';
    }

    /**
     * Date in the format of the application, a dash when there is none.
     *
     * @param  CarbonInterface|null  $moment
     * @return string
     */
    public static function date(?CarbonInterface $moment): string
    {
        return $moment?->format(config('app.date_format')) ?? '-';
    }
}
