<?php

declare(strict_types=1);

namespace App\Dto\Employee\ScienceDegree;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetailsItem;
use App\Contracts\Dto\Model as ModelContract;
use App\Core\Arr;
use App\Models\Relations\ScienceDegree as ScienceDegreeModel;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Science degree of validated Get Employee details mapped to science degree attributes.
 */
#[Map(source: EmployeeDetailsItem::class)]
class Model implements ModelContract
{
    #[Map(source: '[country]')]
    public string $country;

    #[Map(source: '[city]')]
    public string $city;

    #[Map(source: '[degree]')]
    public string $degree;

    #[Map(source: '[institution_name]')]
    public string $institutionName;

    #[Map(source: '[diploma_number]')]
    public string $diplomaNumber;

    #[Map(source: '[speciality]')]
    public string $speciality;

    #[Map(source: '[issued_date]')]
    public ?string $issuedDate;

    /**
     * @return ScienceDegreeModel Unsaved science degree with the mapped attributes.
     */
    public function toModel(): ScienceDegreeModel
    {
        return new ScienceDegreeModel(Arr::toSnakeCase(get_object_vars($this)));
    }
}
