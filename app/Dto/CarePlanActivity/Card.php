<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Identifier;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored activity mapped to the values shown on its page. The columns of the activity hold the values only
 * in the activities stored before the related records.
 */
#[Map(source: CarePlanActivity::class)]
class Card
{
    #[Map(source: '[id]')]
    public int $id;

    #[Map(source: '[uuid]')]
    public ?string $uuid = null;

    #[Map(source: '[id]', transform: [self::class, 'kind'])]
    public string $kind;

    #[Map(source: '[status]')]
    public ?string $status = null;

    #[Map(source: '[id]', transform: [self::class, 'authorName'])]
    public ?string $authorName = null;

    #[Map(source: '[id]', transform: [self::class, 'productUuid'])]
    public ?string $productUuid = null;

    #[Map(source: '[id]', transform: [self::class, 'productCode'])]
    public ?string $productCode = null;

    #[Map(source: '[id]', transform: [self::class, 'programName'])]
    public ?string $programName = null;

    #[Map(source: '[id]', transform: [self::class, 'quantity'])]
    public ?float $quantity = null;

    #[Map(source: '[id]', transform: [self::class, 'quantityUnit'])]
    public ?string $quantityUnit = null;

    #[Map(source: '[id]', transform: [self::class, 'remainingQuantity'])]
    public ?float $remainingQuantity = null;

    #[Map(source: '[id]', transform: [self::class, 'remainingQuantityUnit'])]
    public ?string $remainingQuantityUnit = null;

    #[Map(source: '[id]', transform: [self::class, 'dailyAmount'])]
    public ?float $dailyAmount = null;

    #[Map(source: '[id]', transform: [self::class, 'dailyAmountUnit'])]
    public ?string $dailyAmountUnit = null;

    #[Map(source: '[id]', transform: [self::class, 'reasonCode'])]
    public ?string $reasonCode = null;

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[id]', transform: [self::class, 'reasonReferences'])]
    public array $reasonReferences = [];

    /** @var list<string> */
    #[Map(source: '[id]', transform: [self::class, 'goals'])]
    public array $goals = [];

    #[Map(source: '[id]', transform: [self::class, 'periodStart'])]
    public ?string $periodStart = null;

    #[Map(source: '[id]', transform: [self::class, 'periodEnd'])]
    public ?string $periodEnd = null;

    #[Map(source: '[description]')]
    public ?string $description = null;

    #[Map(source: '[id]', transform: [self::class, 'statusReason'])]
    public ?string $statusReason = null;

    /** @var list<string> */
    #[Map(source: '[outcomeConcepts]', transform: [self::class, 'codes'])]
    public array $outcomes = [];

    /** @var list<string> */
    #[Map(source: '[outcomeReferences]', transform: [self::class, 'uuids'])]
    public array $outcomeReferences = [];

    /**
     * Kind of the activity.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string
     */
    public static function kind(int $id, CarePlanActivity $activity): string
    {
        return $activity->resolvedKind();
    }

    /**
     * Full name of the author, null when the author is not stored.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function authorName(int $id, CarePlanActivity $activity): ?string
    {
        return $activity->author?->party?->fullName;
    }

    /**
     * UUID of the requested product.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function productUuid(int $id, CarePlanActivity $activity): ?string
    {
        return $activity->productUuid();
    }

    /**
     * Code of the type of the requested product.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function productCode(int $id, CarePlanActivity $activity): ?string
    {
        return self::code($activity->productConcept) ?? $activity->productCodeableConcept;
    }

    /**
     * Name of the medical program, its UUID when the dictionary has no such program.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function programName(int $id, CarePlanActivity $activity): ?string
    {
        $programUuid = $activity->programUuid();

        return $programUuid === null
            ? null
            : (dictionary()->medicalPrograms()->firstWhere('id', $programUuid)['name'] ?? $programUuid);
    }

    /**
     * Planned quantity.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return float|null
     */
    public static function quantity(int $id, CarePlanActivity $activity): ?float
    {
        return $activity->plannedQuantity();
    }

    /**
     * Unit of the planned quantity.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function quantityUnit(int $id, CarePlanActivity $activity): ?string
    {
        return self::unit(
            $activity->quantityQuantity?->system ?? $activity->quantitySystem,
            $activity->quantityQuantity?->code ?? $activity->quantityCode,
        );
    }

    /**
     * Quantity left to request.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return float|null
     */
    public static function remainingQuantity(int $id, CarePlanActivity $activity): ?float
    {
        return $activity->remainingQuantityQuantity?->value ?? $activity->remainingQuantity;
    }

    /**
     * Unit of the quantity left to request.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function remainingQuantityUnit(int $id, CarePlanActivity $activity): ?string
    {
        return self::unit(
            $activity->remainingQuantityQuantity?->system ?? $activity->remainingQuantitySystem,
            $activity->remainingQuantityQuantity?->code ?? $activity->remainingQuantityCode,
        );
    }

    /**
     * Daily amount of the medication.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return float|null
     */
    public static function dailyAmount(int $id, CarePlanActivity $activity): ?float
    {
        return $activity->dailyAmountQuantity?->value ?? $activity->dailyAmount;
    }

    /**
     * Unit of the daily amount.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function dailyAmountUnit(int $id, CarePlanActivity $activity): ?string
    {
        return self::unit(
            $activity->dailyAmountQuantity?->system ?? $activity->dailyAmountSystem,
            $activity->dailyAmountQuantity?->code ?? $activity->dailyAmountCode,
        );
    }

    /**
     * Code of the condition the activity is planned because of.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function reasonCode(int $id, CarePlanActivity $activity): ?string
    {
        return self::code($activity->reasonConcepts->first()) ?? $activity->reasonCode;
    }

    /**
     * Medical records the activity is planned because of.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return list<array{uuid: string, type: string}>
     */
    public static function reasonReferences(int $id, CarePlanActivity $activity): array
    {
        if ($activity->reasonReferences->isEmpty()) {
            return array_map(static fn(string $reference): array => [
                'uuid' => Str::after($reference, '/'),
                'type' => Str::snake(Str::before($reference, '/')),
            ], $activity->reasonReference ?? []);
        }

        return DraftFormData::resources($activity->reasonReferences);
    }

    /**
     * Codes of the expected results.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return list<string>
     */
    public static function goals(int $id, CarePlanActivity $activity): array
    {
        return self::codes($activity->goalConcepts) ?: ($activity->goal ?? []);
    }

    /**
     * Start date of the activity.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function periodStart(int $id, CarePlanActivity $activity): ?string
    {
        return $activity->localPeriod()['start']?->format(config('app.date_format'));
    }

    /**
     * End date of the activity.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function periodEnd(int $id, CarePlanActivity $activity): ?string
    {
        return $activity->localPeriod()['end']?->format(config('app.date_format'));
    }

    /**
     * Code of the reason the activity was cancelled or completed for.
     *
     * @param  int  $id
     * @param  CarePlanActivity  $activity
     * @return string|null
     */
    public static function statusReason(int $id, CarePlanActivity $activity): ?string
    {
        return self::code($activity->statusReasonConcept) ?? $activity->statusReason;
    }

    /**
     * Name of the unit, its code when the dictionaries have no such unit.
     *
     * @param  string|null  $dictionary
     * @param  string|null  $code
     * @return string|null
     */
    public static function unit(?string $dictionary, ?string $code): ?string
    {
        return $dictionary === null ? $code : (dictionary()->basics()->descriptionAt($dictionary, $code, null) ?? $code);
    }

    /**
     * Codes of the concepts.
     *
     * @param  Collection<int, CodeableConcept>  $concepts
     * @return list<string>
     */
    public static function codes(Collection $concepts): array
    {
        return $concepts->map(self::code(...))->filter()->values()->all();
    }

    /**
     * UUIDs of the referenced records.
     *
     * @param  Collection<int, Identifier>  $references
     * @return list<string>
     */
    public static function uuids(Collection $references): array
    {
        return $references->pluck('value')->all();
    }

    /**
     * First code of the concept.
     *
     * @param  CodeableConcept|null  $concept
     * @return string|null
     */
    public static function code(?CodeableConcept $concept): ?string
    {
        return $concept?->coding->first()?->code;
    }
}
