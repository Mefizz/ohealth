<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest\Forms;

use App\Core\BaseForm;
use App\Enums\MedicalProgram\FundingSource;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class MedicationDispenseForm extends BaseForm
{
    /**
     * eHealth ID of the medication request being dispensed.
     *
     * @var string
     */
    #[Locked]
    public string $medicationRequestId = '';

    /**
     * eHealth ID of the medical program of the medication request.
     *
     * @var string
     */
    #[Locked]
    public string $medicalProgramId = '';

    /**
     * Funding source of the medical program.
     *
     * @var string
     */
    #[Locked]
    public string $fundingSource = '';

    /**
     * eHealth ID of the division the medication is dispensed in.
     *
     * @var string
     */
    #[Locked]
    public string $divisionId = '';

    /**
     * Medications of the medical program allowed for the medication request.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $participants = [];

    /**
     * eHealth ID of the dispensed medication in the medical program.
     *
     * @var string
     */
    public string $participantId = '';

    /**
     * Confirmation code from the SMS sent to the patient.
     *
     * @var string
     */
    public string $code = '';

    public string $medicationQty = '';

    /**
     * Price of one medication unit.
     *
     * @var string
     */
    public string $sellPrice = '';

    public string $discountAmount = '';

    /**
     * Amount paid by the patient.
     *
     * @var string
     */
    public string $paymentAmount = '';

    /**
     * Number of the payment receipt.
     *
     * @var string
     */
    public string $paymentId = '';

    /**
     * Rules for dispensing the medication. The programs funded by the NHSU require the price and the discount.
     *
     * @return array
     */
    public function rulesForDispense(): array
    {
        $isFundedByNhs = $this->fundingSource === FundingSource::NHS->value;
        $minimumQuantity = $this->participant()['package_min_qty'] ?? null;

        return [
            'medicationRequestId' => ['required', 'uuid'],
            'participantId' => ['required', Rule::in(array_column($this->participants, 'id'))],
            'code' => ['required', 'string', 'min:4', 'max:255'],
            'medicationQty' => ['required', 'numeric', $minimumQuantity === null ? 'gt:0' : "min:$minimumQuantity"],
            'sellPrice' => [Rule::requiredIf($isFundedByNhs), 'nullable', 'numeric', 'gt:0'],
            'discountAmount' => [Rule::requiredIf($isFundedByNhs), 'nullable', 'numeric', 'min:0'],
            'paymentAmount' => ['required', 'numeric', 'min:0'],
            'paymentId' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array
     */
    public function validationAttributes(): array
    {
        return [
            'medicationRequestId' => __('medication-requests.pharmacy.request'),
            'participantId' => __('medication-requests.pharmacy.medication'),
            'code' => __('medication-requests.pharmacy.code'),
            'medicationQty' => __('medication-requests.pharmacy.quantity'),
            'sellPrice' => __('medication-requests.pharmacy.sell_price'),
            'discountAmount' => __('medication-requests.pharmacy.discount_amount'),
            'paymentAmount' => __('medication-requests.pharmacy.payment_amount'),
            'paymentId' => __('medication-requests.pharmacy.payment_id'),
        ];
    }

    /**
     * Get the chosen medication of the medical program.
     *
     * @return array<string, mixed>|null  Null when no medication is chosen
     */
    public function participant(): ?array
    {
        return array_find(
            $this->participants,
            fn (array $participant): bool => $participant['id'] === $this->participantId,
        );
    }
}
