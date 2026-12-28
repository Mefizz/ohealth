<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Enums\DeviceRequest\CodeType;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Period;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * Draft of a care plan activity from the database mapped to form values.
 * Read by index, since a property path would call the relation methods of the model.
 * Properties are named after the form fields, so the form is filled with the DTO itself.
 * The form fields are not nullable, so a value the draft does not have keeps the default of the property.
 */
#[Map(source: CarePlanActivity::class)]
class DraftForm
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[authorReferences]', transform: [self::class, 'author'])]
    public string $authorUuid = '';

    #[Map(source: '[productReferenceIdentifier]', transform: [self::class, 'product'])]
    public string $productId = '';

    #[Map(source: '[productReferenceIdentifier]', if: new IsNotNull(), transform: [DraftFormData::class, 'resourceType'])]
    public string $productType = '';

    #[Map(source: '[productConcept]', if: new IsNotNull(), transform: [self::class, 'system'])]
    public string $productSystem = '';

    #[Map(source: '[productConcept]', transform: [self::class, 'codeType'])]
    public string $codeType = CodeType::DEVICE_DEFINITION->value;

    #[Map(source: '[programIdentifier?][value]', if: new IsNotNull())]
    public string $programId = '';

    #[Map(source: '[quantityQuantity?][value]')]
    public ?float $quantity = null;

    #[Map(source: '[quantityQuantity?][code]', if: new IsNotNull())]
    public string $quantityCode = 'PIECE';

    #[Map(source: '[dailyAmountQuantity?][value]')]
    public ?float $dailyAmount = null;

    #[Map(source: '[scheduledPeriod]', transform: [self::class, 'startDate'])]
    public string $startedAt = '';

    #[Map(source: '[scheduledPeriod]', transform: [self::class, 'endDate'])]
    public string $endedAt = '';

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[reasonReferences]', transform: [DraftFormData::class, 'resources'])]
    public array $reasonReference = [];

    #[Map(source: '[goalConcepts]', transform: [self::class, 'goal'])]
    public string $goal = '';

    #[Map(source: '[description]', if: new IsNotNull())]
    public string $description = '';

    /**
     * UUID of the employee who created the draft.
     *
     * @param  Collection<int, Identifier>  $authors
     * @return string
     */
    public static function author(Collection $authors): string
    {
        return (string) $authors->first()?->value;
    }

    /**
     * UUID of the requested product or the code of its type, an empty string when the draft has none.
     *
     * @param  Identifier|null  $product
     * @param  CarePlanActivity  $activity
     * @return string
     */
    public static function product(?Identifier $product, CarePlanActivity $activity): string
    {
        return (string) ($product?->value ?? $activity->productConcept?->coding->first()?->code);
    }

    /**
     * Dictionary of the type of the requested product.
     *
     * @param  CodeableConcept  $concept
     * @return string
     */
    public static function system(CodeableConcept $concept): string
    {
        return (string) $concept->coding->first()?->system;
    }

    /**
     * Whether the device is requested by its type or its model.
     *
     * @param  CodeableConcept|null  $concept
     * @return string
     */
    public static function codeType(?CodeableConcept $concept): string
    {
        return ($concept === null ? CodeType::DEVICE_DEFINITION : CodeType::CLASSIFICATION_TYPE)->value;
    }

    /**
     * Code of the expected result, an empty string when the draft has none.
     *
     * @param  Collection<int, CodeableConcept>  $goals
     * @return string
     */
    public static function goal(Collection $goals): string
    {
        return DraftFormData::code($goals->first());
    }

    /**
     * First date of the stored period, an empty string when the draft has no period.
     *
     * @param  Period|null  $period
     * @return string
     */
    public static function startDate(?Period $period): string
    {
        return self::date($period?->getRawOriginal('start'));
    }

    /**
     * Last date of the stored period, an empty string when the draft has no period.
     *
     * @param  Period|null  $period
     * @return string
     */
    public static function endDate(?Period $period): string
    {
        return self::date($period?->getRawOriginal('end'));
    }

    /**
     * Moment stored in UTC as a date in the application timezone.
     *
     * @param  string|null  $moment
     * @return string
     */
    protected static function date(?string $moment): string
    {
        return $moment === null
            ? ''
            : CarbonImmutable::parse($moment, 'UTC')->setTimezone(config('app.timezone'))->format(config('app.date_format'));
    }
}
