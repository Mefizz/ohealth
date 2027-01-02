<?php

declare(strict_types=1);

namespace App\Dto\Employee\Qualification;

use App\Dto\EhealthMapping;
use App\Dto\Input\FormCollection;
use App\Dto\Transform\LocalDate;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Qualification of the employee form mapped to the Create Employee Request v2 schema.
 */
#[Map(source: FormCollection::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: '[type]')]
    public ?string $type = null;

    #[Map(source: '[institutionName]')]
    public ?string $institutionName = null;

    #[Map(source: '[speciality]')]
    public ?string $speciality = null;

    #[Map(source: '[issuedDate]', transform: [LocalDate::class, 'toIso'])]
    public ?string $issuedDate = null;

    #[Map(source: '[certificateNumber]')]
    public ?string $certificateNumber = null;

    #[Map(source: '[validTo]', transform: [LocalDate::class, 'toIso'])]
    public ?string $validTo = null;

    #[Map(source: '[additionalInfo]')]
    public ?string $additionalInfo = null;
}
