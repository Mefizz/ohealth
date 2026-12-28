<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of medication dispenses.
 *
 * @extends Collection<int, MedicationDispenseDetails>
 */
class MedicationDispenseGetMany extends Collection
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
            static fn(array|MedicationDispenseDetails $item): MedicationDispenseDetails => $item instanceof MedicationDispenseDetails
                ? $item
                : new MedicationDispenseDetails($item),
            $this->items,
        );
    }
}
