<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest\Forms;

use App\Core\BaseForm;
use App\Rules\InDictionary;
use Livewire\Attributes\Locked;

/**
 * Reason an issued prescription is rejected for.
 */
class MedicationRequestRejectionForm extends BaseForm
{
    /**
     * Dictionary with the reasons.
     */
    public const string REASON_DICTIONARY = 'MEDICATION_REQUEST_REJECT_REASON';

    /**
     * UUID of the prescription being rejected, or of the signed request it is created from.
     *
     * @var string
     */
    #[Locked]
    public string $uuid = '';

    public string $rejectReasonCode = '';

    public string $rejectReason = '';

    /**
     * Rules for signing the rejection.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'rejectReasonCode' => ['required', 'string', new InDictionary(self::REASON_DICTIONARY)],
            'rejectReason' => ['nullable', 'string'],
            ...$this->signingRules(),
        ];
    }

    /**
     * Localized names of the fields for validation errors.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'rejectReasonCode' => __('medication-requests.reject_reason_code'),
            'rejectReason' => __('medication-requests.reject_reason'),
        ];
    }
}
