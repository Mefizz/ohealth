<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Forms;

use App\Core\BaseForm;
use App\Rules\InDictionary;

class CarePlanCompletionForm extends BaseForm
{
    /**
     * Dictionary with the reasons a care plan is completed for.
     */
    public const string REASON_DICTIONARY = 'eHealth/care_plan_complete_reasons';

    public string $statusReason = '';

    /**
     * Rules for completing the care plan.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'statusReason' => ['required', 'string', new InDictionary(self::REASON_DICTIONARY)],
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array
     */
    public function validationAttributes(): array
    {
        return ['statusReason' => __('care-plan.status_reason')];
    }
}
