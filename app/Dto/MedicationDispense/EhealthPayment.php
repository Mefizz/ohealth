<?php

declare(strict_types=1);

namespace App\Dto\MedicationDispense;

use App\Dto\EhealthMapping;
use App\Livewire\MedicationRequest\Forms\MedicationDispenseForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Payment of the patient in the format expected by the eHealth API. It is added to the created medication dispense
 * before signing.
 */
#[Map(source: MedicationDispenseForm::class)]
class EhealthPayment
{
    use EhealthMapping;

    #[Map(source: 'paymentAmount', transform: [self::class, 'amount'])]
    public float $paymentAmount;

    public string $paymentId = '';

    /**
     * Entered amount as a number.
     *
     * @param  string  $paymentAmount
     * @return float
     */
    public static function amount(string $paymentAmount): float
    {
        return (float) $paymentAmount;
    }

    /**
     * {@inheritDoc}
     */
    protected function keepWhenSet(): array
    {
        return ['payment_amount'];
    }
}
