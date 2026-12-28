<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated list of approvals.
 *
 * @extends Collection<int, ApprovalDetails>
 */
class ApprovalGetMany extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(?iterable $items = [])
    {
        parent::__construct($items);

        $this->items = array_map(
            static fn(array|ApprovalDetails $item): ApprovalDetails => $item instanceof ApprovalDetails
                ? $item
                : new ApprovalDetails($item),
            $this->items,
        );
    }
}
