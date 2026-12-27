<?php

declare(strict_types=1);

namespace App\Dto\DosageInstruction;

use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm;

/**
 * Dosage instruction of a prescription in the format expected by the eHealth API.
 */
class Ehealth
{
    /**
     * Dictionary of the units a medication is counted in.
     */
    public const string UNIT_SYSTEM = 'MEDICATION_UNIT';

    /**
     * Dosage instruction of the draft: a prescription has one way of taking the medication.
     *
     * @param  string  $signature
     * @param  MedicationRequestDraftForm  $form
     * @return array<string, mixed>
     */
    public static function fromForm(string $signature, MedicationRequestDraftForm $form): array
    {
        return [
            'sequence' => 1,
            'text' => $form->signatureText(),
            'as_needed_boolean' => false,
            'max_dose_per_period' => [
                'numerator' => self::dose($form->maxDosePerPeriod, $form->quantityCode),
                'denominator' => ['value' => 1, 'unit' => 'd', 'system' => 'eHealth/ucum/units', 'code' => 'd'],
            ],
            'max_dose_per_administration' => self::dose($form->maxDosePerAdministration, $form->quantityCode),
            ...($form->patientInstruction === '' ? [] : ['patient_instruction' => $form->patientInstruction]),
        ];
    }

    /**
     * Dose in the units of the medication.
     *
     * @param  int|float|string|null  $value
     * @param  string  $unit
     * @return array{value: float, unit: string, system: string, code: string}
     */
    protected static function dose(int|float|string|null $value, string $unit): array
    {
        return ['value' => (float) $value, 'unit' => $unit, 'system' => self::UNIT_SYSTEM, 'code' => $unit];
    }
}
