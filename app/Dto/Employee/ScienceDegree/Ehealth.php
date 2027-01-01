<?php

declare(strict_types=1);

namespace App\Dto\Employee\ScienceDegree;

use App\Dto\EhealthMapping;
use App\Dto\Input\FormCollection;
use App\Dto\Transform\LocalDate;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Science degree of the employee form mapped to the Create Employee Request v2 schema.
 */
#[Map(source: FormCollection::class)]
class Ehealth
{
    use EhealthMapping;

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

    #[Map(source: '[issuedDate]', transform: [LocalDate::class, 'toIso'])]
    public ?string $issuedDate = null;
}
