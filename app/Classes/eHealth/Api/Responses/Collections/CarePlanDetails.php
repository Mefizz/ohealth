<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated data of one care plan with snake_case keys, as returned by eHealth.
 * Get by id and a request eHealth processes at once return the whole care plan, while an item of a list holds only a part
 * of its fields. Category and terms of service are wrapped as EhealthCodeableConcept.
 *
 * @extends Collection<string, mixed>
 */
class CarePlanDetails extends Collection
{
    /**
     * @param  iterable|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        if (is_array($this->get('category'))) {
            $this->put('category', new EhealthCodeableConcept($this->get('category')));
        }

        if (is_array($this->get('terms_of_service'))) {
            $this->put('terms_of_service', new EhealthCodeableConcept($this->get('terms_of_service')));
        }
    }
}
