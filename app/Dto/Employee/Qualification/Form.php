<?php

declare(strict_types=1);

namespace App\Dto\Employee\Qualification;

use App\Dto\Input\FormCollection;
use App\Dto\Transform\LocalDate;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored or requested qualification with camelCase keys mapped to the fields of the employee form.
 */
#[Map(source: FormCollection::class)]
class Form
{
    #[Map(source: '[type]')]
    public ?string $type = null;

    #[Map(source: '[institutionName]')]
    public ?string $institutionName = null;

    #[Map(source: '[speciality]')]
    public ?string $speciality = null;

    #[Map(source: '[issuedDate]', transform: [LocalDate::class, 'toForm'])]
    public ?string $issuedDate = null;

    #[Map(source: '[certificateNumber]')]
    public ?string $certificateNumber = null;

    #[Map(source: '[validTo]', transform: [LocalDate::class, 'toForm'])]
    public ?string $validTo = null;

    #[Map(source: '[additionalInfo]')]
    public ?string $additionalInfo = null;
}
