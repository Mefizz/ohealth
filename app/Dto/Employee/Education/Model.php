<?php

declare(strict_types=1);

namespace App\Dto\Employee\Education;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetailsItem;
use App\Contracts\Dto\Model as ModelContract;
use App\Core\Arr;
use App\Models\Relations\Education as EducationModel;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Education of validated Get Employee details mapped to education attributes.
 */
#[Map(source: EmployeeDetailsItem::class)]
class Model implements ModelContract
{
    #[Map(source: '[country]')]
    public string $country;

    #[Map(source: '[city]')]
    public string $city;

    #[Map(source: '[institution_name]')]
    public string $institutionName;

    #[Map(source: '[speciality]')]
    public string $speciality;

    #[Map(source: '[degree]')]
    public string $degree;

    #[Map(source: '[diploma_number]')]
    public string $diplomaNumber;

    #[Map(source: '[issued_date]')]
    public ?string $issuedDate;

    /**
     * @return EducationModel Unsaved education with the mapped attributes.
     */
    public function toModel(): EducationModel
    {
        return new EducationModel(Arr::toSnakeCase(get_object_vars($this)));
    }
}
