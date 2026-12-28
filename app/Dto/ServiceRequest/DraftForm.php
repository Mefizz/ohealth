<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Enums\ResourceType;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * Service request draft from the database mapped to form values.
 * Read by index, since a property path would call the relation methods of the model.
 * Properties are named after the form fields, so the form is filled with the DTO itself.
 * The form fields are not nullable, so a value the draft does not have keeps the default of the property.
 */
#[Map(source: ServiceRequestRequest::class)]
class DraftForm
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[subjectReference?][value]', if: new IsNotNull())]
    public string $patientUuid = '';

    #[Map(source: '[context?][value]', if: new IsNotNull())]
    public string $encounterUuid = '';

    #[Map(source: '[requesterEmployee?][value]', if: new IsNotNull())]
    public string $requesterEmployeeUuid = '';

    #[Map(source: '[requesterLegalEntity?][value]', if: new IsNotNull())]
    public string $requesterLegalEntityUuid = '';

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[basedOnReferences]', transform: [self::class, 'resources'])]
    public array $basedOn = [];

    #[Map(source: '[serviceId]')]
    public string $serviceId;

    #[Map(source: '[codeReference]', if: new IsNotNull(), transform: [self::class, 'resourceType'])]
    public string $serviceType = ResourceType::SERVICE->value;

    #[Map(source: '[category]', transform: [self::class, 'code'])]
    public string $category = '';

    #[Map(source: '[priority?][text]', if: new IsNotNull())]
    public string $priority = 'routine';

    #[Map(source: '[quantityQuantity?][value]', if: new IsNotNull())]
    public float $quantity = 1;

    #[Map(source: '[quantityQuantity?][system]', if: new IsNotNull())]
    public string $quantitySystem = 'SERVICE_UNIT';

    #[Map(source: '[quantityQuantity?][code]', if: new IsNotNull())]
    public string $quantityCode = 'PIECE';

    #[Map(source: '[startedAt]', transform: [self::class, 'date'])]
    public string $startedAt = '';

    #[Map(source: '[startedAt]', transform: [self::class, 'time'])]
    public string $startTime = '';

    #[Map(source: '[endedAt]', transform: [self::class, 'date'])]
    public string $endedAt = '';

    #[Map(source: '[endedAt]', transform: [self::class, 'time'])]
    public string $endTime = '';

    #[Map(source: '[programId]', if: new IsNotNull())]
    public string $programId = '';

    #[Map(source: '[note]', if: new IsNotNull())]
    public string $note = '';

    #[Map(source: '[patientInstruction]', if: new IsNotNull())]
    public string $patientInstruction = '';

    #[Map(source: '[informWith]', if: new IsNotNull())]
    public string $informWith = '';

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[reasonReference]', if: new IsNotNull())]
    public array $reasonReference = [];

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[supportingInfo]', if: new IsNotNull())]
    public array $supportingInfo = [];

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[permittedReferences]', transform: [self::class, 'resources'])]
    public array $permittedResources = [];

    #[Map(source: '[performer?][value]', if: new IsNotNull())]
    public string $performer = '';

    #[Map(source: '[locationReference?][value]', if: new IsNotNull())]
    public string $locationReference = '';

    #[Map(source: '[performerType]', transform: [self::class, 'code'])]
    public string $performerType = '';

    /**
     * Resource type the stored identifier refers to.
     *
     * @param  Identifier  $identifier
     * @return string
     */
    public static function resourceType(Identifier $identifier): string
    {
        return self::code($identifier->type->first());
    }

    /**
     * UUIDs and resource types of the stored references.
     *
     * @param  Collection<int, Identifier>  $identifiers
     * @return list<array{uuid: string, type: string}>
     */
    public static function resources(Collection $identifiers): array
    {
        return $identifiers
            ->map(static fn(Identifier $identifier): array => ['uuid' => $identifier->value, 'type' => self::resourceType($identifier)])
            ->all();
    }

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
     * Date of the stored moment in the date format of the form, an empty string when there is none.
     *
     * @param  CarbonInterface|null  $moment
     * @return string
     */
    public static function date(?CarbonInterface $moment): string
    {
        return (string) $moment?->format(config('app.date_format'));
    }

    /**
     * Time of the stored moment, an empty string when there is none.
     *
     * @param  CarbonInterface|null  $moment
     * @return string
     */
    public static function time(?CarbonInterface $moment): string
    {
        return (string) $moment?->format('H:i');
    }
}
