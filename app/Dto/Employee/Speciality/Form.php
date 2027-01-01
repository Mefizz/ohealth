<?php

declare(strict_types=1);

namespace App\Dto\Employee\Speciality;

use App\Dto\Input\FormCollection;
use App\Dto\Transform\LocalDate;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored or requested speciality with camelCase keys mapped to the fields of the employee form.
 */
#[Map(source: FormCollection::class)]
class Form
{
    #[Map(source: '[speciality]')]
    public ?string $speciality = null;

    #[Map(source: '[specialityOfficio]', transform: [self::class, 'flag'])]
    public ?bool $specialityOfficio = null;

    #[Map(source: '[level]')]
    public ?string $level = null;

    #[Map(source: '[qualificationType]')]
    public ?string $qualificationType = null;

    #[Map(source: '[attestationName]')]
    public ?string $attestationName = null;

    #[Map(source: '[attestationDate]', transform: [LocalDate::class, 'toForm'])]
    public ?string $attestationDate = null;

    #[Map(source: '[validToDate]', transform: [LocalDate::class, 'toForm'])]
    public ?string $validToDate = null;

    #[Map(source: '[certificateNumber]')]
    public ?string $certificateNumber = null;

    /**
     * Primary speciality flag as a boolean, null when it is absent.
     *
     * @param  mixed  $value
     * @return bool|null
     */
    public static function flag(mixed $value): ?bool
    {
        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
