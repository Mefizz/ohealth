<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of medication requests.
 *
 * @extends Collection<int, MedicationRequestDetails>
 */
class MedicationRequestGetMany extends Collection
{
    /**
     * Wrap every item into its own collection.
     *
     * @param  iterable|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn (array|MedicationRequestDetails $item): MedicationRequestDetails => $item instanceof MedicationRequestDetails
                ? $item
                : new MedicationRequestDetails($item),
            $this->items
        );
    }
}
