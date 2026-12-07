<?php

declare(strict_types=1);

namespace App\Dto\Employee\Speciality;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetailsItem;
use App\Contracts\Dto\Model as ModelContract;
use App\Core\Arr;
use App\Models\Relations\Speciality as SpecialityModel;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Speciality of validated Get Employee details mapped to speciality attributes.
 */
#[Map(source: EmployeeDetailsItem::class)]
class Model implements ModelContract
{
    #[Map(source: '[speciality]')]
    public string $speciality;

    #[Map(source: '[speciality_officio]')]
    public bool $specialityOfficio;

    #[Map(source: '[level]')]
    public string $level;

    #[Map(source: '[qualification_type]')]
    public string $qualificationType;

    #[Map(source: '[attestation_name]')]
    public string $attestationName;

    #[Map(source: '[attestation_date]')]
    public string $attestationDate;

    #[Map(source: '[valid_to_date]')]
    public ?string $validToDate;

    #[Map(source: '[certificate_number]')]
    public string $certificateNumber;

    /**
     * @return SpecialityModel Unsaved speciality with the mapped attributes.
     */
    public function toModel(): SpecialityModel
    {
        return new SpecialityModel(Arr::toSnakeCase(get_object_vars($this)));
    }
}
