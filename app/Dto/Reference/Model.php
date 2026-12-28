<?php

declare(strict_types=1);

namespace App\Dto\Reference;

use App\Dto\Identifier\Model as IdentifierModel;
use App\Enums\ResourceType;

/**
 * Reference to a resource mapped to database attributes, built from the UUID of the resource held by the form
 * or from a validated eHealth response. The identifier is stored on its own, as the record the referencing entity points to.
 * Only eHealth gives the display value.
 */
class Model
{
    public function __construct(public IdentifierModel $identifier, public ?string $displayValue = null) {}

    /**
     * Reference from a validated eHealth response, null when the response has none.
     *
     * @param  array{identifier: array, display_value?: string|null}|null  $reference
     * @return self|null
     */
    public static function map(?array $reference): ?self
    {
        return empty($reference)
            ? null
            : new self(IdentifierModel::map($reference['identifier']), $reference['display_value'] ?? null);
    }

    /**
     * References from a validated eHealth response, an empty list when the response has none.
     *
     * @param  list<array{identifier: array, display_value?: string|null}>|null  $references
     * @return list<self>
     */
    public static function mapMany(?array $references): array
    {
        return array_map(self::map(...), $references ?? []);
    }

    /**
     * Reference to the employee with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function employee(string $uuid): self
    {
        return self::reference($uuid, ResourceType::EMPLOYEE);
    }

    /**
     * Reference to the legal entity with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function legalEntity(string $uuid): self
    {
        return self::reference($uuid, ResourceType::LEGAL_ENTITY);
    }

    /**
     * Reference to the patient with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function patient(string $uuid): self
    {
        return self::reference($uuid, ResourceType::PATIENT);
    }

    /**
     * Reference to the encounter with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function encounter(string $uuid): self
    {
        return self::reference($uuid, ResourceType::ENCOUNTER);
    }

    /**
     * Reference to the medical program with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function medicalProgram(string $uuid): self
    {
        return self::reference($uuid, ResourceType::MEDICAL_PROGRAM);
    }

    /**
     * Reference to the division with the given UUID.
     *
     * @param  string  $uuid
     * @return self
     */
    public static function division(string $uuid): self
    {
        return self::reference($uuid, ResourceType::DIVISION);
    }

    /**
     * Reference to the medication with the given UUID.
     *
     * @param  string  $uuid
     * @param  string|null  $name
     * @return self
     */
    public static function medication(string $uuid, ?string $name = null): self
    {
        $reference = self::reference($uuid, ResourceType::MEDICATION);
        $reference->displayValue = $name;

        return $reference;
    }

    /**
     * Reference to the service or the group of services with the given UUID.
     *
     * @param  string  $uuid
     * @param  string  $type  Code of the resource type
     * @return self
     */
    public static function service(string $uuid, string $type): self
    {
        return self::reference($uuid, ResourceType::from($type));
    }

    /**
     * References to the resources selected in the form, each given with its UUID and type.
     *
     * @param  list<array{uuid: string, type: string}>  $resources
     * @return list<self>
     */
    public static function resources(array $resources): array
    {
        return array_map(
            static fn(array $resource): self => self::reference($resource['uuid'], ResourceType::from($resource['type'])),
            $resources,
        );
    }

    /**
     * References to the employees with the given UUIDs; an empty selection and a repeated employee are skipped.
     *
     * @param  list<string|null>  $uuids
     * @return list<self>
     */
    public static function employees(array $uuids): array
    {
        return array_map(self::employee(...), array_values(array_unique(array_filter($uuids))));
    }

    /**
     * References to the episodes of care selected in the form, each given with its UUID.
     *
     * @param  list<array{uuid: string}>  $episodes
     * @return list<self>
     */
    public static function episodesOfCare(array $episodes): array
    {
        return array_map(
            static fn(string $uuid): self => self::reference($uuid, ResourceType::EPISODE_OF_CARE),
            array_column($episodes, 'uuid'),
        );
    }

    /**
     * Reference to the resource of the given type, identified by its UUID.
     *
     * @param  string  $uuid
     * @param  ResourceType  $resourceType
     * @return self
     */
    protected static function reference(string $uuid, ResourceType $resourceType): self
    {
        return new self(IdentifierModel::map([
            'value' => $uuid,
            'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $resourceType->value]]],
        ]));
    }
}
