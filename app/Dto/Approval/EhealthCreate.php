<?php

declare(strict_types=1);

namespace App\Dto\Approval;

use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Enums\ResourceType;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Create payload of a stored approval of a care plan in the format expected by the eHealth API.
 * Read by index, since a property path would call the relation methods of the model.
 */
#[Map(source: Approval::class)]
class EhealthCreate
{
    use EhealthMapping;

    /** @var list<ReferenceEhealth> */
    #[Map(source: '[approvable]', transform: [self::class, 'resources'])]
    public array $resources;

    #[Map(source: '[grantedTo]', transform: [self::class, 'employee'])]
    public ReferenceEhealth $grantedTo;

    #[Map(source: '[accessLevel]')]
    public string $accessLevel;

    #[Map(source: '[authorizeWith]')]
    public ?string $authorizeWith = null;

    /**
     * Reference to the care plan the access is granted to.
     *
     * @param  CarePlan  $carePlan
     * @return list<ReferenceEhealth>
     */
    public static function resources(CarePlan $carePlan): array
    {
        return ReferenceEhealth::resources([['uuid' => $carePlan->uuid, 'type' => ResourceType::CARE_PLAN->value]]);
    }

    /**
     * Reference to the employee who gets the access.
     *
     * @param  Identifier  $identifier
     * @return ReferenceEhealth
     */
    public static function employee(Identifier $identifier): ReferenceEhealth
    {
        return ReferenceEhealth::employee($identifier->value);
    }
}
