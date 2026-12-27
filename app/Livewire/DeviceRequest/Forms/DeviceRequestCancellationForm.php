<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest\Forms;

use App\Core\BaseForm;
use App\Enums\Person\DeviceRequestStatus;
use App\Rules\InDictionary;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

class DeviceRequestCancellationForm extends BaseForm
{
    /**
     * eHealth ID of the device request being revoked or marked as entered in error.
     *
     * @var string
     */
    #[Locked]
    public string $uuid = '';

    /**
     * Status the device request gets: revoked when it is no longer needed, entered in error when it is issued by mistake.
     *
     * @var DeviceRequestStatus
     */
    #[Locked]
    public DeviceRequestStatus $status = DeviceRequestStatus::REVOKED;

    public string $statusReason = '';

    public string $explanation = '';

    /**
     * Rules for signing the change. The explanation is required only for a device request issued by mistake.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'statusReason' => ['required', 'string', new InDictionary($this->reasonDictionary())],
            'explanation' => [Rule::requiredIf(!$this->isRevocation()), 'nullable', 'string'],
            ...$this->signingRules(),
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
            'statusReason' => __('device-requests.labels.reason'),
            'explanation' => __('device-requests.labels.explanation'),
        ];
    }

    /**
     * Dictionary with the reasons of the selected action.
     *
     * @return string
     */
    public function reasonDictionary(): string
    {
        return $this->isRevocation() ? 'device_request_revoke_reasons' : 'device_request_mark_in_error_reasons';
    }

    /**
     * Whether the device request is revoked, not marked as entered in error.
     *
     * @return bool
     */
    public function isRevocation(): bool
    {
        return $this->status === DeviceRequestStatus::REVOKED;
    }
}
