<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity\Forms;

use App\Core\BaseForm;
use App\Rules\InDictionary;

class CarePlanActivityCancellationForm extends BaseForm
{
    /**
     * Dictionary with the reasons an activity is cancelled for.
     */
    public const string REASON_DICTIONARY = 'eHealth/care_plan_activity_cancel_reasons';

    public string $statusReason = '';

    /**
     * Rules for signing the cancellation.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'statusReason' => ['required', 'string', new InDictionary(self::REASON_DICTIONARY)],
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
        return ['statusReason' => __('care-plan.status_reason')];
    }
}
