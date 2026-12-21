<?php

declare(strict_types=1);

namespace App\Livewire\Referral\Forms;

use App\Enums\MedicalProgram\Type;
use App\Models\Employee\Employee;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Form;

class TakeIntoWorkForm extends Form
{
    /**
     * UUID of the referral being taken into work.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $referralUuid = null;

    public string $programId = '';

    /**
     * UUID of the user's employee the referral is taken into work by.
     *
     * @var string
     */
    public string $employeeUuid = '';

    /**
     * Fill the form for the given search result. The referral program is preselected while it is active.
     *
     * @param  array  $referral
     * @return void
     */
    public function fillFromReferral(array $referral): void
    {
        $this->reset();

        $programId = (string) data_get($referral, 'program.identifier.value');

        $this->referralUuid = $referral['id'];
        $this->programId = array_key_exists($programId, $this->programOptions()) ? $programId : '';
        $this->employeeUuid = (string) array_key_first($this->employeeOptions());
    }

    /**
     * Employees of the authorized user that can take a referral into work, ordered by role priority:
     * full name and position by UUID.
     *
     * @return array<string, string>
     */
    public function employeeOptions(): array
    {
        $positions = dictionary()->basics()->byName('POSITION')->asCodeDescription();

        return Auth::user()->getDiagnosticReportWriterEmployees()
            ->mapWithKeys(static fn (Employee $employee): array => [
                $employee->uuid => $employee->fullName.' — '.($positions->get($employee->position) ?? $employee->position),
            ])
            ->all();
    }

    /**
     * Active medical programs for services, name by UUID.
     *
     * @return array<string, string>
     */
    public function programOptions(): array
    {
        return dictionary()->medicalPrograms()
            ->where('is_active', true)
            ->where('type', Type::SERVICE->value)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Rules for taking a referral into work: Use Service Request requires a medical program.
     *
     * @return array
     */
    protected function rules(): array
    {
        return [
            'programId' => ['required', Rule::in(array_keys($this->programOptions()))],
            'employeeUuid' => ['required', Rule::in(array_keys($this->employeeOptions()))],
        ];
    }

    /**
     * Redefine field names for error messages.
     *
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        return [
            'programId' => __('referrals.modals.take_into_work.program_label'),
            'employeeUuid' => __('forms.acting_position'),
        ];
    }
}
