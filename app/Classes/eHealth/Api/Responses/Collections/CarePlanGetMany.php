<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of care plans, each holding the fields eHealth returns in a list.
 *
 * @extends Collection<int, CarePlanDetails>
 */
class CarePlanGetMany extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn (array|CarePlanDetails $item): CarePlanDetails => $item instanceof CarePlanDetails
                ? $item
                : new CarePlanDetails($item),
            $this->items
        );
    }
}
