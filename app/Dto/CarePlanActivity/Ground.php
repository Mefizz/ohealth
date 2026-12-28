<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Observation;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

/**
 * Medical record of the patient an activity can be planned because of, mapped to the values it is chosen by.
 */
#[Map(source: Condition::class)]
#[Map(source: DiagnosticReport::class)]
#[Map(source: Observation::class)]
class Ground
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[uuid]', if: new SourceClass(Condition::class), transform: [self::class, 'conditionName'])]
    #[Map(source: '[uuid]', if: new SourceClass(DiagnosticReport::class), transform: [self::class, 'reportName'])]
    #[Map(source: '[uuid]', if: new SourceClass(Observation::class), transform: [self::class, 'observationName'])]
    public string $name;

    #[Map(source: '[onsetDate]', if: new SourceClass(Condition::class), transform: [self::class, 'date'])]
    #[Map(source: '[issued]', if: new SourceClass(DiagnosticReport::class), transform: [self::class, 'date'])]
    #[Map(source: '[issued]', if: new SourceClass(Observation::class), transform: [self::class, 'date'])]
    public string $date;

    /**
     * Name of the diagnosis from the dictionary of its code, its text or the code when the dictionary has no name.
     *
     * @param  string  $uuid
     * @param  Condition  $condition
     * @return string
     */
    public static function conditionName(string $uuid, Condition $condition): string
    {
        $coding = $condition->code?->coding->first();

        $description = match ($coding?->system) {
            'eHealth/ICD10_AM/condition_codes' => $coding->icd10?->description,
            'eHealth/ICPC2/condition_codes' => dictionary()->basics()->descriptionAt($coding->system, $coding->code, $condition->ehealthInsertedAt),
            default => null,
        };

        return $description ?: ($condition->code?->text ?: ($coding?->code ?: __('care-plan.ground_name_unavailable')));
    }

    /**
     * Name of the service of the diagnostic report.
     *
     * @param  string  $uuid
     * @param  DiagnosticReport  $report
     * @return string
     */
    public static function reportName(string $uuid, DiagnosticReport $report): string
    {
        return $report->code?->displayValue ?: ($report->code?->value ?: __('care-plan.reason_reference_types.diagnostic_report'));
    }

    /**
     * Name of the observation.
     *
     * @param  string  $uuid
     * @param  Observation  $observation
     * @return string
     */
    public static function observationName(string $uuid, Observation $observation): string
    {
        return $observation->code?->text ?: __('care-plan.reason_reference_types.observation');
    }

    /**
     * Date in the format of the application, a dash when there is none.
     *
     * @param  string|null  $moment
     * @return string
     */
    public static function date(?string $moment): string
    {
        return $moment === null ? '-' : CarbonImmutable::parse($moment)->format(config('app.date_format'));
    }
}
