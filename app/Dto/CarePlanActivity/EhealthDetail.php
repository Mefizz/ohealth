<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Period;
use App\Models\MedicalEvents\Sql\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Detail of the create payload of a care plan activity: the requested product, its quantity, program, grounds and period.
 * The status and the prohibition flag are not read from the stored activity: eHealth creates activities only as scheduled
 * and not prohibited.
 */
#[Map(source: CarePlanActivity::class)]
class EhealthDetail
{
    #[Map(source: '[kind]')]
    public string $kind;

    #[Map(if: false)]
    public string $status = CarePlanActivity::STATUS_SCHEDULED;

    #[Map(if: false)]
    public bool $doNotPerform = false;

    #[Map(source: '[description]')]
    public ?string $description = null;

    #[Map(source: '[productReferenceIdentifier]', transform: [Ehealth::class, 'reference'])]
    public ?ReferenceEhealth $productReference = null;

    #[Map(source: '[productConcept]', transform: [self::class, 'concept'])]
    public ?CodeableConceptEhealth $productCodeableConcept = null;

    #[Map(source: '[programIdentifier]', transform: [Ehealth::class, 'reference'])]
    public ?ReferenceEhealth $program = null;

    /** @var array{value: int|float, system: string|null, code: string|null}|null */
    #[Map(source: '[quantityQuantity]', transform: [self::class, 'quantity'])]
    public ?array $quantity = null;

    /** @var array{value: int|float, system: string|null, code: string|null}|null */
    #[Map(source: '[dailyAmountQuantity]', transform: [self::class, 'quantity'])]
    public ?array $dailyAmount = null;

    #[Map(source: '[locationIdentifier]', transform: [Ehealth::class, 'reference'])]
    public ?ReferenceEhealth $location = null;

    #[Map(source: '[performerIdentifier]', transform: [Ehealth::class, 'reference'])]
    public ?ReferenceEhealth $performer = null;

    /** @var array{start: string, end: string|null}|null */
    #[Map(source: '[scheduledPeriod]', transform: [self::class, 'period'])]
    public ?array $scheduledPeriod = null;

    #[Map(source: '[scheduledTiming]')]
    public ?array $scheduledTiming = null;

    #[Map(source: '[scheduledString]')]
    public ?string $scheduledString = null;

    /** @var list<ReferenceEhealth> */
    #[Map(source: '[reasonReferences]', transform: [Ehealth::class, 'references'])]
    public array $reasonReference = [];

    /** @var list<CodeableConceptEhealth> */
    #[Map(source: '[reasonConcepts]', transform: [self::class, 'concepts'])]
    public array $reasonCode = [];

    /** @var list<CodeableConceptEhealth> */
    #[Map(source: '[goalConcepts]', transform: [self::class, 'concepts'])]
    public array $goal = [];

    /**
     * Stored quantity in the units it is counted in; a whole number is sent as an integer.
     *
     * @param  Quantity|null  $quantity
     * @return array{value: int|float, system: string|null, code: string|null}|null
     */
    public static function quantity(?Quantity $quantity): ?array
    {
        return $quantity === null ? null : [
            'value' => fmod($quantity->value, 1.0) === 0.0 ? (int) $quantity->value : $quantity->value,
            'system' => $quantity->system,
            'code' => $quantity->code,
        ];
    }

    /**
     * Stored period as ISO 8601 date-times in UTC.
     *
     * @param  Period|null  $period
     * @return array{start: string, end: string|null}|null
     */
    public static function period(?Period $period): ?array
    {
        return $period === null ? null : array_map(
            static fn(?string $moment): ?string => $moment === null
                ? null
                : CarbonImmutable::parse($moment, 'UTC')->toIso8601ZuluString(),
            ['start' => $period->getRawOriginal('start'), 'end' => $period->getRawOriginal('end')],
        );
    }

    /**
     * Stored codeable concept with its codes and dictionaries, null when the activity has none.
     *
     * @param  CodeableConcept|null  $concept
     * @return CodeableConceptEhealth|null
     */
    public static function concept(?CodeableConcept $concept): ?CodeableConceptEhealth
    {
        return $concept === null ? null : (self::concepts(collect([$concept]))[0] ?? null);
    }

    /**
     * Stored codeable concepts with their codes and dictionaries.
     *
     * @param  Collection<int, CodeableConcept>  $concepts
     * @return list<CodeableConceptEhealth>
     */
    public static function concepts(Collection $concepts): array
    {
        return $concepts
            ->map(static fn(CodeableConcept $concept): ?CodeableConceptEhealth => CodeableConceptEhealth::map([
                'coding' => $concept->coding
                    ->map(static fn(Coding $coding): array => ['system' => $coding->system, 'code' => $coding->code])
                    ->all(),
            ]))
            ->filter()
            ->values()
            ->all();
    }
}
