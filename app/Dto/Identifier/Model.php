<?php

declare(strict_types=1);

namespace App\Dto\Identifier;

use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Input\FormIdentifier;
use App\Enums\ResourceType;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Identifier from the form mapped to database attributes.
 */
#[Map(source: FormIdentifier::class)]
class Model
{
    #[Map(source: '[value]')]
    public string $value;

    #[Map(source: '[type]', transform: [CodeableConceptModel::class, 'map'])]
    public CodeableConceptModel $type;

    /**
     * Form value mapped to this DTO.
     * The array is wrapped as FormIdentifier, since the mapper maps only objects.
     *
     * @param  array  $identifier
     * @return self
     */
    public static function map(array $identifier): self
    {
        return objectMapper()->map(new FormIdentifier($identifier), self::class);
    }

    /**
     * Reference to a resource of the given type, e.g. a supporting info record whose type is known only at runtime.
     *
     * @param  string  $uuid  UUID of the referenced resource
     * @param  ResourceType  $resourceType
     * @return self
     */
    public static function reference(string $uuid, ResourceType $resourceType): self
    {
        return self::map($resourceType->identifier($uuid));
    }

    /**
     * Reference to an employee, for #[Map] as `transform: [IdentifierModel::class, 'employee']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function employee(string $uuid): self
    {
        return self::reference($uuid, ResourceType::EMPLOYEE);
    }

    /**
     * Reference to a legal entity, for #[Map] as `transform: [IdentifierModel::class, 'legalEntity']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function legalEntity(string $uuid): self
    {
        return self::reference($uuid, ResourceType::LEGAL_ENTITY);
    }

    /**
     * Reference to a patient, for #[Map] as `transform: [IdentifierModel::class, 'patient']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function patient(string $uuid): self
    {
        return self::reference($uuid, ResourceType::PATIENT);
    }

    /**
     * Reference to an encounter, for #[Map] as `transform: [IdentifierModel::class, 'encounter']`.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function encounter(string $uuid): self
    {
        return self::reference($uuid, ResourceType::ENCOUNTER);
    }
}
