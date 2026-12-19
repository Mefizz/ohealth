<?php

declare(strict_types=1);

namespace App\Dto\MedicationDispense;

use App\Dto\EhealthMapping;
use App\Livewire\MedicationRequest\Forms\MedicationDispenseForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Medication dispense payload in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: MedicationDispenseForm::class)]
class Ehealth
{
    use EhealthMapping;

    public string $medicationRequestId;

    #[Map(source: 'medicationRequestId', transform: [self::class, 'today'])]
    public string $dispensedAt;

    public string $divisionId;

    public string $medicalProgramId;

    #[Map(source: 'participantId', transform: [self::class, 'details'])]
    public array $dispenseDetails;

    /**
     * Date of the dispense.
     *
     * @return string
     */
    public static function today(): string
    {
        return today()->toDateString();
    }

    /**
     * Dispensed medication with its quantity and price. The prices are left out when they are not entered.
     *
     * @param  string  $participantId  Medication of the medical program
     * @param  MedicationDispenseForm  $form
     * @return list<array<string, string|float>>
     */
    public static function details(string $participantId, MedicationDispenseForm $form): array
    {
        $quantity = (float) $form->medicationQty;
        $sellPrice = self::amount($form->sellPrice);

        return [
            array_filter([
                'program_medication_id' => $participantId,
                'medication_id' => $form->participant()['medication_id'] ?? null,
                'medication_qty' => $quantity,
                'sell_price' => $sellPrice,
                'sell_amount' => $sellPrice === null ? null : round($sellPrice * $quantity, 2),
                'discount_amount' => self::amount($form->discountAmount),
            ], static fn (string|float|null $value): bool => $value !== null),
        ];
    }

    /**
     * Entered amount as a number, null when it is not entered.
     *
     * @param  string  $amount
     * @return float|null
     */
    protected static function amount(string $amount): ?float
    {
        return $amount === '' ? null : (float) $amount;
    }

    /**
     * {@inheritDoc}
     */
    protected function keepWhenSet(): array
    {
        return ['dispense_details'];
    }
}
