<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of service requests.
 *
 * @extends Collection<int, ServiceRequestDetails>
 */
class ServiceRequestGetMany extends Collection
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
            static fn (array|ServiceRequestDetails $item): ServiceRequestDetails => $item instanceof ServiceRequestDetails
                ? $item
                : new ServiceRequestDetails($item),
            $this->items
        );
    }
}
