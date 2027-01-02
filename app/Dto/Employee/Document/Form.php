<?php

declare(strict_types=1);

namespace App\Dto\Employee\Document;

use App\Dto\Input\FormCollection;
use App\Dto\Transform\LocalDate;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored or requested document with camelCase keys mapped to the fields of the employee form.
 */
#[Map(source: FormCollection::class)]
class Form
{
    #[Map(source: '[type]')]
    public ?string $type = null;

    #[Map(source: '[number]')]
    public ?string $number = null;

    #[Map(source: '[issuedBy]')]
    public ?string $issuedBy = null;

    #[Map(source: '[issuedAt]', transform: [LocalDate::class, 'toForm'])]
    public ?string $issuedAt = null;

    #[Map(source: '[expirationDate]')]
    public ?string $expirationDate = null;
}
