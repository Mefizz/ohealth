<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated results of checking the medical programs of the request.
 *
 * @extends Collection<int, ProgramQualificationDetails>
 */
class ProgramQualificationGetMany extends Collection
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
            static fn (array|ProgramQualificationDetails $item): ProgramQualificationDetails => $item instanceof ProgramQualificationDetails
                ? $item
                : new ProgramQualificationDetails($item),
            $this->items
        );
    }
}
