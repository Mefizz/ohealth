<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest\Forms;

use Livewire\Attributes\Locked;
use Livewire\Form;

class ServiceRequestReleaseForm extends Form
{
    /**
     * eHealth ID of the service request being released.
     *
     * @var string
     */
    #[Locked]
    public string $releasingId = '';

    public string $explanatoryLetter = '';

    /**
     * Rules for releasing a service request taken into work.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'explanatoryLetter' => ['required', 'string'],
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
            'explanatoryLetter' => __('referrals.modals.cancel_usage.letter_label'),
        ];
    }
}
