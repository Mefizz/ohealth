<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity\Forms;

use App\Core\BaseForm;
use App\Rules\InDictionary;

class CarePlanActivityCompletionForm extends BaseForm
{
    /**
     * Dictionary with the reasons an activity is completed for.
     */
    public const string REASON_DICTIONARY = 'eHealth/care_plan_activity_complete_reasons';

    /**
     * Dictionary with the outcomes of a completed activity.
     */
    public const string OUTCOME_DICTIONARY = 'eHealth/care_plan_activity_outcomes';

    public string $statusReason = '';

    public string $outcome = '';

    /**
     * Rules for completing the activity.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'statusReason' => ['required', 'string', new InDictionary(self::REASON_DICTIONARY)],
            'outcome' => ['required', 'string', new InDictionary(self::OUTCOME_DICTIONARY)],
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
            'statusReason' => __('care-plan.status_reason'),
            'outcome' => __('care-plan.outcome_dictionary'),
        ];
    }
}
