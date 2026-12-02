<?php

declare(strict_types=1);

namespace App\Dto\Transform\Ehealth;

use App\Dto\Identifier\Ehealth as IdentifierEhealth;
use App\Enums\ResourceType;
use Symfony\Component\ObjectMapper\TransformCallableInterface;

/**
 * Reference to a resource for #[Map], used as `transform: new Reference(ResourceType::EMPLOYEE)`.
 * Builds the reference from the UUID of the resource held by the form, or a list of references from a list of them.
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
     * @return array{identifier: IdentifierEhealth}|list<array{identifier: IdentifierEhealth}>
     */
    public function __invoke(mixed $value, object $source, ?object $target): array
    {
        if (!is_array($value)) {
            return $this->reference($value);
        }

        // A list is mapped item by item, skipping the empty and repeated ones
        $uuids = array_unique(array_filter(array_map(static fn (mixed $item): mixed => is_array($item) ? ($item['uuid'] ?? null) : $item, $value)));

        return array_map($this->reference(...), array_values($uuids));
    }

    /**
     * Reference to the resource with the given UUID.
     *
     * @param  string  $uuid
     * @return array{identifier: IdentifierEhealth}
     */
    protected function reference(string $uuid): array
    {
        return [
            'identifier' => IdentifierEhealth::map([
                'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $this->resourceType->value]]],
                'value' => $uuid
            ])
        ];
    }
}
