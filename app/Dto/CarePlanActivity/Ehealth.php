<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Identifier;
use Illuminate\Support\Collection;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Create payload of a stored care plan activity in the format expected by the eHealth API.
 * Read by index, since a property path would call the relation methods of the model.
 */
#[Map(source: CarePlanActivity::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: '[uuid]')]
    public string $id;

    /** @var list<ReferenceEhealth> */
    #[Map(source: '[authorReferences]', transform: [self::class, 'references'])]
    public array $author;

    #[Map(source: '[carePlanReference]', transform: [self::class, 'reference'])]
    public ReferenceEhealth $carePlan;

    #[Map(source: '[kind]', transform: [self::class, 'detail'])]
    public EhealthDetail $detail;

    /**
     * References to the resources of the stored identifiers.
     *
     * @param  Collection<int, Identifier>  $identifiers
     * @return list<ReferenceEhealth>
     */
    public static function references(Collection $identifiers): array
    {
        return ReferenceEhealth::resources(DraftFormData::resources($identifiers));
    }

    /**
     * Reference to the resource of the stored identifier, null when the activity has none.
     *
     * @param  Identifier|null  $identifier
     * @return ReferenceEhealth|null
     */
    public static function reference(?Identifier $identifier): ?ReferenceEhealth
    {
        return $identifier === null ? null : self::references(collect([$identifier]))[0];
    }

    /**
     * What the activity requests.
     *
     * @param  string  $kind
     * @param  CarePlanActivity  $activity
     * @return EhealthDetail
     */
    public static function detail(string $kind, CarePlanActivity $activity): EhealthDetail
    {
        return objectMapper()->map($activity, EhealthDetail::class);
    }
}
