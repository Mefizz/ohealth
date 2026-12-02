<?php

declare(strict_types=1);

namespace App\Dto\Transform\Model;

use App\Dto\Identifier\Model as IdentifierModel;
use App\Enums\ResourceType;
use Symfony\Component\ObjectMapper\TransformCallableInterface;

/**
 * Reference to a resource as a stored identifier, for #[Map], used as `transform: new Reference(ResourceType::EMPLOYEE)`.
 * Builds the identifier from the UUID of the resource held by the form, or a list of identifiers from a list of them.
 *
 * @implements TransformCallableInterface<object, object>
 */
class Reference implements TransformCallableInterface
{
    public function __construct(protected ResourceType $resourceType)
    {
    }

    /**
     * @param  mixed  $value  UUID of the referenced resource, or a list of UUIDs or of items with a `uuid`, e.g. the selected episodes
     * @param  object  $source
     * @param  object|null  $target
     * @return IdentifierModel|list<IdentifierModel>
     */
    public function __invoke(mixed $value, object $source, ?object $target): IdentifierModel|array
    {
        if (!is_array($value)) {
            return $this->identifier($value);
        }

        // A list is mapped item by item, skipping the empty and repeated ones
        $uuids = array_unique(array_filter(array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['uuid'] ?? null) : $item, $value)));

        return array_map($this->identifier(...), array_values($uuids));
    }

    /**
     * Identifier of the resource with the given UUID.
     *
     * @param  string  $uuid
     * @return IdentifierModel
     */
    protected function identifier(string $uuid): IdentifierModel
    {
        return IdentifierModel::map([
            'value' => $uuid,
            'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $this->resourceType->value]]]
        ]);
    }
}
