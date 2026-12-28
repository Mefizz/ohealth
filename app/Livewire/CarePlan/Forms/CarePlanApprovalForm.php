<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Forms;

use App\Enums\Person\AuthenticationMethod;
use App\Models\Employee\Employee;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Form;

class CarePlanApprovalForm extends Form
{
    /**
     * eHealth ID of the employee who gets the access.
     *
     * @var string
     */
    public string $employeeUuid = '';

    /**
     * eHealth ID of the authentication method the patient confirms the approval with.
     *
     * @var string
     */
    public string $authMethodUuid = '';

    public string $verificationCode = '';

    public bool $offlineAcknowledged = false;

    /**
     * Rules for requesting an approval.
     *
     * @param  list<string>|null  $authMethodUuids  Methods the patient has, null when the patient does not confirm the approval
     * @return array
     */
    public function requestRules(?array $authMethodUuids): array
    {
        return [
            'employeeUuid' => ['bail', 'required', 'uuid', $this->isEmployeeOfLegalEntity(...)],
            'authMethodUuid' => $authMethodUuids === null ? ['nullable'] : ['required', 'string', Rule::in($authMethodUuids)],
        ];
    }

    /**
     * Rules for confirming an approval with a code or with documents.
     *
     * @param  AuthenticationMethod  $confirmation
     * @return array
     */
    public function confirmationRules(AuthenticationMethod $confirmation): array
    {
        return $confirmation === AuthenticationMethod::OFFLINE
            ? ['offlineAcknowledged' => ['accepted']]
            : ['verificationCode' => ['required', 'digits:4']];
    }

    /**
     * Error messages of the rules.
     *
     * @return array
     */
    public function messages(): array
    {
        return [
            'authMethodUuid.required' => __('care-plan.approval_auth_method_invalid'),
            'authMethodUuid.in' => __('care-plan.approval_auth_method_invalid'),
            'offlineAcknowledged.accepted' => __('care-plan.approval_offline_acknowledgement_required'),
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
            'employeeUuid' => __('care-plan.employee'),
            'verificationCode' => __('forms.confirmation_code_from_SMS'),
        ];
    }

    /**
     * Check that the employee works in the current legal entity, as eHealth requires.
     *
     * @param  string  $attribute
     * @param  string  $value
     * @param  Closure  $fail
     * @return void
     */
    protected function isEmployeeOfLegalEntity(string $attribute, string $value, Closure $fail): void
    {
        if (!Employee::carePlanApprovalRecipients(legalEntity())->whereUuid($value)->exists()) {
            $fail(__('care-plan.employee_not_found'));
        }
    }
}
