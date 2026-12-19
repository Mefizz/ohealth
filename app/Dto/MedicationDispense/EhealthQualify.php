<?php

declare(strict_types=1);

namespace App\Dto\MedicationDispense;

use App\Dto\EhealthMapping;
use App\Livewire\MedicationRequest\Forms\MedicationDispenseForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Payload for checking the medical program of a medication request in the format expected by the eHealth API.
 */
#[Map(source: MedicationDispenseForm::class)]
class EhealthQualify
{
    use EhealthMapping;

    public string $divisionId;

    #[Map(source: 'medicalProgramId', transform: [self::class, 'programs'])]
    public array $programs;

    /**
     * Medical program as the list of programs to check.
     *
     * @param  string  $medicalProgramId
     * @return list<array{id: string}>
     */
    public static function programs(string $medicalProgramId): array
    {
        return [['id' => $medicalProgramId]];
    }
}
