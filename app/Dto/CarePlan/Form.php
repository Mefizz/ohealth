<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Enums\ResourceType;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Identifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * Care plan draft from the database mapped to form values.
 * Read by index, since a property path would call the relation methods of the model.
 * Properties are named after the form fields, so the form is filled with the DTO itself.
 * The form fields are not nullable, so a value the draft does not have keeps the default of the property.
 */
#[Map(source: CarePlan::class)]
class Form
{
    #[Map(source: '[id]')]
    public int $carePlanId;

    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[title]')]
    public string $title;

    #[Map(source: '[context]', if: new IsNotNull())]
    public string $context = '';

    #[Map(source: '[description]', if: new IsNotNull())]
    public string $description = '';

    #[Map(source: '[note]', if: new IsNotNull())]
    public string $note = '';

    #[Map(source: '[categoryConcept]', transform: [self::class, 'code'])]
    public string $category = '';

    #[Map(source: '[effectivePeriod][start]', transform: [self::class, 'date'])]
    public string $periodStart;

    #[Map(source: '[effectivePeriod][start]', transform: [self::class, 'time'])]
    public string $periodStartTime;

    #[Map(source: '[effectivePeriod][end]', transform: [self::class, 'date'])]
    public string $periodEnd = '';

    /** @var list<string> */
    #[Map(source: '[contributors]', transform: [self::class, 'uuids'])]
    public array $coAuthors;

    /** @var list<array{uuid: string}> */
    #[Map(source: '[supportingInfoReferences]', transform: [self::class, 'episodes'])]
    public array $episodes;

    /** @var list<array{uuid: string}> */
    #[Map(source: '[supportingInfoReferences]', transform: [self::class, 'medicalRecords'])]
    public array $medicalRecords;

    /**
     * Code the stored codeable concept holds, an empty string when the draft has none.
     *
     * @param  CodeableConcept|null  $codeableConcept
     * @return string
     */
    public static function code(?CodeableConcept $codeableConcept): string
    {
        return (string) $codeableConcept?->coding->first()?->code;
    }

    /**
     * Date part of the stored moment, which the period reads as "d.m.Y H:i" in the app timezone,
     * in the date format of the form. An empty string when the period has no such bound.
     *
     * @param  string|null  $moment
     * @return string
     */
    public static function date(?string $moment): string
    {
        return $moment === null
            ? ''
            : CarbonImmutable::createFromFormat('d.m.Y H:i', $moment)->format(config('app.date_format'));
    }

    /**
     * Time part of the stored moment, which the period reads as "d.m.Y H:i" in the app timezone.
     *
     * @param  string  $moment
     * @return string
     */
    public static function time(string $moment): string
    {
        return Str::after($moment, ' ');
    }

    /**
     * UUIDs of the resources the stored identifiers refer to.
     *
     * @param  Collection<int, Identifier>  $identifiers
     * @return list<string>
     */
    public static function uuids(Collection $identifiers): array
    {
        return $identifiers->pluck('value')->all();
    }

    /**
     * Episodes of care among the supporting info of the draft.
     *
     * @param  Collection<int, Identifier>  $supportingInfo
     * @return list<array{uuid: string}>
     */
    public static function episodes(Collection $supportingInfo): array
    {
        return self::references($supportingInfo->filter(self::isEpisode(...)));
    }

    /**
     * Medical records among the supporting info of the draft, which is everything but the episodes of care.
     *
     * @param  Collection<int, Identifier>  $supportingInfo
     * @return list<array{uuid: string}>
     */
    public static function medicalRecords(Collection $supportingInfo): array
    {
        return self::references($supportingInfo->reject(self::isEpisode(...)));
    }

    /**
     * Whether the stored identifier refers to an episode of care.
     *
     * @param  Identifier  $identifier
     * @return bool
     */
    protected static function isEpisode(Identifier $identifier): bool
    {
        return $identifier->type->first()?->coding->first()?->code === ResourceType::EPISODE_OF_CARE->value;
    }

    /**
     * Stored identifiers as the rows the form lists.
     *
     * @param  Collection<int, Identifier>  $identifiers
     * @return list<array{uuid: string}>
     */
    protected static function references(Collection $identifiers): array
    {
        return $identifiers
            ->map(static fn(Identifier $identifier): array => ['uuid' => $identifier->value])
            ->values()
            ->all();
    }
}
