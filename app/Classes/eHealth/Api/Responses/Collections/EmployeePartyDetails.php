<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated party of Get Employee details with snake_case keys.
 * Documents are wrapped as EmployeeDetailsItem and phones as PhoneCreate.
 *
 * @extends Collection<string, mixed>
 */
class EmployeePartyDetails extends Collection
{
    /**
     * @param  iterable<string, mixed>|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        if ($this->has('documents')) {
            $this->put('documents', collect($this->get('documents'))
                ->map(fn (array|Collection $document): EmployeeDetailsItem => $document instanceof EmployeeDetailsItem
                    ? $document
                    : new EmployeeDetailsItem($document))
                ->values()
                ->all());
        }

        if ($this->has('phones')) {
            $this->put('phones', collect($this->get('phones'))
                ->map(fn (array|Collection $phone): PhoneCreate => $phone instanceof PhoneCreate
                    ? $phone
                    : new PhoneCreate($phone))
                ->values()
                ->all());
        }
    }
}
