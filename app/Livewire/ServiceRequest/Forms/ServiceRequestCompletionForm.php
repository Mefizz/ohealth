<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest\Forms;

use App\Enums\ResourceType;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Form;

class ServiceRequestCompletionForm extends Form
{
    /**
     * eHealth ID of the service request being completed.
     *
     * @var string
     */
    #[Locked]
    public string $completingId = '';

    /**
     * Type of the medical record the service request is completed with.
     *
     * @var string
     */
    public string $resourceType = ResourceType::ENCOUNTER->value;

    /**
     * eHealth ID of the medical record the service request is completed with.
     *
     * @var string
     */
    public string $resourceUuid = '';

    /**
     * Rules for completing a service request.
     * Only the records of the patient that refer to the service request are accepted.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'resourceType' => ['required', 'string', Rule::in($this->component->completionTypes)],
            'resourceUuid' => [
                'required',
                'string',
                Rule::in(array_column($this->component->completionResources, 'uuid')),
            ],
        ];
    }

    /**
     * Error messages for the medical record selection.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'resourceType.in' => __('care-plan.referral_complete_invalid_emz_type'),
            'resourceUuid.required' => __('care-plan.referral_complete_emz_required'),
            'resourceUuid.in' => __('care-plan.referral_complete_emz_not_linked'),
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
            'resourceType' => __('care-plan.referral_complete_emz_type'),
            'resourceUuid' => __('care-plan.referral_complete_emz_select'),
        ];
    }
}
