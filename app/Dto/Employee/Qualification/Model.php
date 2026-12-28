<?php

declare(strict_types=1);

namespace App\Dto\Employee\Qualification;

use App\Classes\eHealth\Api\Responses\Collections\EmployeeDetailsItem;
use App\Contracts\Dto\Model as ModelContract;
use App\Core\Arr;
use App\Models\Relations\Qualification as QualificationModel;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Qualification of validated Get Employee details mapped to qualification attributes.
 */
#[Map(source: EmployeeDetailsItem::class)]
class Model implements ModelContract
{
    #[Map(source: '[type]')]
    public string $type;

    #[Map(source: '[institution_name]')]
    public string $institutionName;

    #[Map(source: '[speciality]')]
    public string $speciality;

    #[Map(source: '[issued_date]')]
    public ?string $issuedDate;

    #[Map(source: '[certificate_number]')]
    public ?string $certificateNumber;

    #[Map(source: '[valid_to]')]
    public ?string $validTo;

    #[Map(source: '[additional_info]')]
    public ?string $additionalInfo;

    /**
     * @return QualificationModel Unsaved qualification with the mapped attributes.
     */
    public function toModel(): QualificationModel
    {
        return new QualificationModel(Arr::toSnakeCase(get_object_vars($this)));
    }
}
