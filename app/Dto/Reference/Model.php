<?php

declare(strict_types=1);

namespace App\Dto\Reference;

use App\Dto\Identifier\Model as IdentifierModel;
use App\Dto\Input\FormCollection;
use App\Enums\ResourceType;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Reference to another resource as it is stored: the identifier of the referenced resource.
 * A nested DTO like CodeableConcept and Identifier: the identifier is mapped by Identifier\Model.
 */
#[Map(source: FormCollection::class)]
class Model
{
    #[Map(source: '[identifier]', transform: [IdentifierModel::class, 'map'])]
    public IdentifierModel $identifier;

    /**
     * Reference to the resource of the given type with the given UUID.
     * The array is wrapped as FormCollection, since the mapper maps only objects.
     *
     * @param  string  $uuid
     * @param  ResourceType  $resourceType
     * @return self
     */
    public static function map(string $uuid, ResourceType $resourceType): self
    {
        return objectMapper()->map(new FormCollection(['identifier' => $resourceType->identifier($uuid)]), self::class);
    }

    /**
     * References to the selected employees, for #[Map] as `transform: [ReferenceModel::class, 'employees']`.
     * An empty selection and a repeated employee are skipped.
     *
     * @param  list<string|null>  $uuids
     * @return list<self>
     */
    public static function employees(array $uuids): array
    {
        return array_map(
            static fn (string $uuid): self => self::map($uuid, ResourceType::EMPLOYEE),
            array_values(array_unique(array_filter($uuids)))
        );
    }

    /**
     * References to the selected episodes of care, for #[Map] as `transform: [ReferenceModel::class, 'episodesOfCare']`.
     *
     * @param  list<array{uuid: string}>  $episodes
     * @return list<self>
     */
    public static function episodesOfCare(array $episodes): array
    {
        return array_map(
            static fn (string $uuid): self => self::map($uuid, ResourceType::EPISODE_OF_CARE),
            array_values(array_unique(array_filter(array_column($episodes, 'uuid'))))
        );
    }
}
