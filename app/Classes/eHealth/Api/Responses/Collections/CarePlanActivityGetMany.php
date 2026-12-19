<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of care plan activities.
 *
 * @extends Collection<int, CarePlanActivityDetails>
 */
class CarePlanActivityGetMany extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn (array|CarePlanActivityDetails $item): CarePlanActivityDetails => $item instanceof CarePlanActivityDetails
                ? $item
                : new CarePlanActivityDetails($item),
            $this->items
        );
    }
}
