<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of models of medical devices.
 *
 * @extends Collection<int, DeviceDefinitionDetails>
 */
class DeviceDefinitionGetMany extends Collection
{
    /**
     * Wrap every item into its own collection.
     *
     * @param  iterable|null  $items
     */
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|DeviceDefinitionDetails $item): DeviceDefinitionDetails => $item instanceof DeviceDefinitionDetails
                ? $item
                : new DeviceDefinitionDetails($item),
            $this->items,
        );
    }
}
