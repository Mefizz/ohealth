<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest\Forms;

use Livewire\Attributes\Locked;
use Livewire\Form;

class DeviceRequestSmsForm extends Form
{
    /**
     * eHealth ID of the device request the SMS is about.
     *
     * @var string
     */
    #[Locked]
    public string $uuid = '';

    /**
     * Masked phone number the SMS is sent to.
     *
     * @var string
     */
    #[Locked]
    public string $phone = '';

    public bool $isPhoneConfirmed = false;

    /**
     * Rules for sending the SMS again, which can be done once.
     *
     * @return array
     */
    protected function rules(): array
    {
        return ['isPhoneConfirmed' => ['accepted']];
    }

    /**
     * Redefine error messages.
     *
     * @return array
     */
    public function messages(): array
    {
        return ['isPhoneConfirmed.accepted' => __('device-requests.validation.sms_phone_required')];
    }
}
