<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Enums\ResourceType;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * Care plan draft from the database mapped to form values.
 * Read by index, since a property path would call the relation methods of the model.
 * Properties are named after the form fields, so the form is filled with the DTO itself.
 * Empty nullable attributes keep the empty defaults, since the form fields are not nullable.
 * The author is not mapped: the form shows the author's name, which the component resolves for the terms of service.
 */
#[Map(source: CarePlan::class)]
class Form
{
    /**
     * UUID of the care plan document, kept so signing the draft sends the same document.
     *
     * @var string
     */
    #[Map(source: '[uuid]')]
    public string $uuid;

    /**
     * Title of the care plan.
     *
     * @var string
     */
    #[Map(source: '[title]', if: new IsNotNull())]
    public string $title = '';

    /**
     * Intent of the care plan, always `order`.
     *
     * @var string
     */
    #[Map(source: '[intent]', if: new IsNotNull())]
    public string $intent = 'order';

    /**
     * Free-text context of the care plan.
     *
     * @var string
     */
    #[Map(source: '[context]', if: new IsNotNull())]
    public string $context = '';

    /**
     * Extended description of the care plan.
     *
     * @var string
     */
    #[Map(source: '[description]', if: new IsNotNull())]
    public string $description = '';

    /**
     * Notes of the care plan.
     *
     * @var string
     */
    #[Map(source: '[note]', if: new IsNotNull())]
    public string $note = '';

    /**
     * ID of the patient's authentication method the patient is informed with.
     *
     * @var string
     */
    #[Map(source: '[informWith]', if: new IsNotNull())]
    public string $informWith = '';

    /**
     * Conditions of the encounter the care plan addresses, as codeable concepts.
     *
     * @var list<array<string, mixed>>
     */
    #[Map(source: '[addresses]', if: new IsNotNull())]
    public array $addresses = [];

    /**
     * Category code from the eHealth/care_plan_categories dictionary.
     *
     * @var string
     */
    #[Map(source: '[categoryConcept]', transform: [self::class, 'code'])]
    public string $category = '';

    /**
     * Terms of service code from the PROVIDING_CONDITION dictionary.
     *
     * @var string
     */
    #[Map(source: '[termsOfServiceConcept]', transform: [self::class, 'code'])]
    public string $termsOfService = '';

    /**
     * UUID of the encounter the care plan is based on.
     *
     * @var string
     */
    #[Map(source: '[encounterIdentifier]', transform: [self::class, 'value'])]
    public string $encounter = '';

    /**
     * UUIDs of the co-author employees, in the stored order.
     *
     * @var list<string>
     */
    #[Map(source: '[contributors]', transform: [self::class, 'values'])]
    public array $coAuthors = [];

    /**
     * Attached episodes; their names and dates are resolved by the component.
     *
     * @var list<array{uuid: string}>
     */
    #[Map(source: '[supportingInfoReferences]', transform: [self::class, 'episodes'])]
    public array $episodes = [];

    /**
     * Attached medical records other than episodes.
     *
     * @var list<array{type: string, uuid: string, name: string}>
     */
    #[Map(source: '[supportingInfoReferences]', transform: [self::class, 'medicalRecords'])]
    public array $medicalRecords = [];

    /**
     * Start date of the period in the application date format and timezone.
     *
     * @var string
     */
    #[Map(source: '[effectivePeriod]', transform: [self::class, 'startDate'])]
    public string $periodStart = '';

    /**
     * Start time of the period in the application timezone.
     *
     * @var string
     */
    #[Map(source: '[effectivePeriod]', transform: [self::class, 'startTime'])]
    public string $periodStartTime = '';

    /**
     * End date of the period in the application date format and timezone, empty for an open-ended care plan.
     *
     * @var string
     */
    #[Map(source: '[effectivePeriod]', transform: [self::class, 'endDate'])]
    public string $periodEnd = '';

    /**
     * End time of the period in the application timezone, empty for an open-ended care plan.
     *
     * @var string
     */
    #[Map(source: '[effectivePeriod]', transform: [self::class, 'endTime'])]
    public string $periodEndTime = '';

    /**
     * Code of the first coding of a stored codeable concept.
     *
     * @param  CodeableConcept|null  $concept
     * @return string
     */
    public static function code(?CodeableConcept $concept): string
    {
        return (string) ($concept?->coding->first()?->code ?? '');
    }

    /**
     * Value of a stored identifier.
     *
     * @param  Identifier|null  $identifier
     * @return string
     */
    public static function value(?Identifier $identifier): string
    {
        return (string) ($identifier?->value ?? '');
    }

    /**
     * Values of stored identifiers.
     *
     * @param  Collection<int, Identifier>  $identifiers
     * @return list<string>
     */
    public static function values(Collection $identifiers): array
    {
        return $identifiers->map(static fn (Identifier $identifier): string => (string) $identifier->value)->values()->all();
    }

    /**
     * Supporting info references to episodes of care.
     *
     * @param  Collection<int, Identifier>  $references
     * @return list<array{uuid: string}>
     */
    public static function episodes(Collection $references): array
    {
        return $references
            ->filter(static fn (Identifier $reference): bool => self::type($reference) === ResourceType::EPISODE_OF_CARE->value)
            ->map(static fn (Identifier $reference): array => ['uuid' => (string) $reference->value])
            ->values()
            ->all();
    }

    /**
     * Supporting info references to medical records other than episodes, with the stored label as the name.
     *
     * @param  Collection<int, Identifier>  $references
     * @return list<array{type: string, uuid: string, name: string}>
     */
    public static function medicalRecords(Collection $references): array
    {
        return $references
            ->reject(static fn (Identifier $reference): bool => self::type($reference) === ResourceType::EPISODE_OF_CARE->value)
            ->map(static fn (Identifier $reference): array => [
                'type' => self::type($reference),
                'uuid' => (string) $reference->value,
                'name' => (string) ($reference->displayValue ?? $reference->value),
            ])
            ->values()
            ->all();
    }

    /**
     * Start date of the stored period.
     *
     * @param  Period|null  $period
     * @return string
     */
    public static function startDate(?Period $period): string
    {
        return self::boundary($period, 'start', config('app.date_format'));
    }

    /**
     * Start time of the stored period.
     *
     * @param  Period|null  $period
     * @return string
     */
    public static function startTime(?Period $period): string
    {
        return self::boundary($period, 'start', 'H:i:s');
    }

    /**
     * End date of the stored period.
     *
     * @param  Period|null  $period
     * @return string
     */
    public static function endDate(?Period $period): string
    {
        return self::boundary($period, 'end', config('app.date_format'));
    }

    /**
     * End time of the stored period.
     *
     * @param  Period|null  $period
     * @return string
     */
    public static function endTime(?Period $period): string
    {
        return self::boundary($period, 'end', 'H:i:s');
    }

    /**
     * Stored UTC boundary of the period in the application timezone.
     * The raw value is read, since the model cast drops the seconds the end of the day keeps.
     *
     * @param  Period|null  $period
     * @param  string  $boundary  `start` or `end`
     * @param  string  $format
     * @return string
     */
    protected static function boundary(?Period $period, string $boundary, string $format): string
    {
        $value = $period?->getRawOriginal($boundary);

        return $value === null
            ? ''
            : CarbonImmutable::parse($value, 'UTC')->setTimezone(config('app.timezone'))->format($format);
    }

    /**
     * Resource type code of a stored reference.
     *
     * @param  Identifier  $reference
     * @return string
     */
    protected static function type(Identifier $reference): string
    {
        return (string) ($reference->type->first()?->coding->first()?->code ?? '');
    }
}
