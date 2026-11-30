<?php

declare(strict_types=1);

namespace App\Dto\Reference;

use App\Dto\Identifier\Ehealth as IdentifierEhealth;
use App\Dto\Input\FormCollection;
use App\Enums\ResourceType;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Reference to another resource in the format expected by the eHealth API: `{"identifier": {...}}`.
 * A nested DTO like CodeableConcept and Coding: the identifier is mapped by Identifier\Ehealth.
 */
#[Map(source: FormCollection::class)]
class Ehealth
{
    #[Map(source: '[identifier]', transform: [IdentifierEhealth::class, 'map'])]
    public IdentifierEhealth $identifier;

    /**
     * Reference to a resource of the given type, e.g. a supporting info record whose type is known only at runtime.
     * The array is wrapped as FormCollection, since the mapper maps only objects.
     *
     * @param  string  $uuid  UUID of the referenced resource
     * @param  ResourceType  $resourceType
     * @return self
     */
    public static function reference(string $uuid, ResourceType $resourceType): self
    {
        return objectMapper()->map(new FormCollection(['identifier' => $resourceType->identifier($uuid)]), self::class);
    }

    /**
     * Reference to an employee, for #[Map] as `transform: [ReferenceEhealth::class, 'employee']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function employee(string $uuid): self
    {
        return self::reference($uuid, ResourceType::EMPLOYEE);
    }

    /**
     * Reference to a legal entity, for #[Map] as `transform: [ReferenceEhealth::class, 'legalEntity']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function legalEntity(string $uuid): self
    {
        return self::reference($uuid, ResourceType::LEGAL_ENTITY);
    }

    /**
     * Reference to an encounter, for #[Map] as `transform: [ReferenceEhealth::class, 'encounter']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function encounter(string $uuid): self
    {
        return self::reference($uuid, ResourceType::ENCOUNTER);
    }
}
