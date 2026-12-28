<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of configurations of eHealth.
 *
 * @extends Collection<int, ConfigurationDetails>
 */
class ConfigurationGetMany extends Collection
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
            static fn(array|ConfigurationDetails $item): ConfigurationDetails => $item instanceof ConfigurationDetails
                ? $item
                : new ConfigurationDetails($item),
            $this->items,
        );
    }
}
