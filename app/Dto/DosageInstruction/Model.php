<?php

declare(strict_types=1);

namespace App\Dto\DosageInstruction;

use App\Core\Arr;
use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm;

/**
 * Dosage instruction mapped to database attributes from a prescription draft or from a validated eHealth response.
 * The nested values are stored with camelCase keys.
 */
class Model
{
    /**
     * Columns that hold nested values.
     */
    protected const array NESTED = [
        'additional_instruction',
        'timing',
        'as_needed_codeable_concept',
        'site',
        'route',
        'method',
        'dose_and_rate',
        'max_dose_per_period',
        'max_dose_per_administration',
        'max_dose_per_lifetime',
    ];

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(public array $attributes) {}

    /**
     * Dosage instructions from a validated eHealth response. The dose and rate is a single object there and a list
     * in the database.
     *
     * @param  list<array>|null  $instructions
     * @return list<self>
     */
    public static function mapMany(?array $instructions): array
    {
        return array_map(static function (array $instruction): self {
            $attributes = [
                'sequence' => $instruction['sequence'],
                'text' => $instruction['text'],
                'patient_instruction' => $instruction['patient_instruction'] ?? null,
                'as_needed_boolean' => $instruction['as_needed_boolean'] ?? false,
            ];

            foreach (self::NESTED as $column) {
                $value = $instruction[$column] ?? null;
                $attributes[$column] = empty($value) ? null : Arr::toCamelCase($value);
            }

            if ($attributes['dose_and_rate'] !== null && !array_is_list($attributes['dose_and_rate'])) {
                $attributes['dose_and_rate'] = [$attributes['dose_and_rate']];
            }

            return new self($attributes);
        }, $instructions ?? []);
    }

    /**
     * The only dosage instruction of a prescription draft.
     *
     * @param  string  $signature
     * @param  MedicationRequestDraftForm  $form
     * @return list<self>
     */
    public static function fromForm(string $signature, MedicationRequestDraftForm $form): array
    {
        return self::mapMany([Ehealth::fromForm($signature, $form)]);
    }
}
