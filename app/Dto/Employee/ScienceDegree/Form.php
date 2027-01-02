<?php

declare(strict_types=1);

namespace App\Dto\Employee\ScienceDegree;

use App\Dto\Input\FormCollection;
use App\Dto\Transform\LocalDate;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored or requested science degree with camelCase keys mapped to the fields of the employee form.
 */
#[Map(source: FormCollection::class)]
class Form
{
    #[Map(source: '[country]')]
    public ?string $country = null;

    #[Map(source: '[city]')]
    public ?string $city = null;

    #[Map(source: '[degree]')]
    public ?string $degree = null;

    #[Map(source: '[institutionName]')]
    public ?string $institutionName = null;

    #[Map(source: '[diplomaNumber]')]
    public ?string $diplomaNumber = null;

    #[Map(source: '[speciality]')]
    public ?string $speciality = null;

    #[Map(source: '[issuedDate]', transform: [LocalDate::class, 'toForm'])]
    public ?string $issuedDate = null;
}
