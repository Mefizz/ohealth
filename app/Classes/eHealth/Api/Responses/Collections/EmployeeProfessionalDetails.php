<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated professional block of Get Employee details (doctor, med_admin, pharmacist) with snake_case keys.
 * Educations, specialities and qualifications are wrapped as EmployeeDetailsItem.
 * science_degree becomes a list: empty for a null degree, one item otherwise.
 * An absent key stays absent.
 *
 * @extends Collection<string, mixed>
 */
class EmployeeProfessionalDetails extends Collection
{
    /**
     * @param  iterable<string, mixed>|null  $items
     */
    public function __construct(iterable|null $items = [])
    {
        parent::__construct($items);

        foreach (['educations', 'specialities', 'qualifications'] as $section) {
            if ($this->has($section)) {
                $this->put($section, $this->wrapItems($this->get($section)));
            }
        }

        if ($this->has('science_degree')) {
            $scienceDegree = $this->get('science_degree');
            $this->put('science_degree', $this->wrapItems(
                is_array($scienceDegree) && !array_is_list($scienceDegree) ? [$scienceDegree] : $scienceDegree
            ));
        }
    }

    /**
     * @param  iterable<int, array|Collection>|null  $items
     * @return list<EmployeeDetailsItem>
     */
    protected function wrapItems(?iterable $items): array
    {
        return collect($items)
            ->map(fn (array|Collection $item): EmployeeDetailsItem => $item instanceof EmployeeDetailsItem
                ? $item
                : new EmployeeDetailsItem($item))
            ->values()
            ->all();
    }
}
