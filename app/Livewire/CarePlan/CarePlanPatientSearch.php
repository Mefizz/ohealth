<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Livewire\CarePlan\Forms\PatientSearchForm as Form;
use App\Models\Person\Person;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Searches for the patient a new care plan is created for.
 */
class CarePlanPatientSearch extends Component
{
    public Form $form;

    /**
     * Patients matching the last search.
     *
     * @var list<array{id: int, name: string, birthDate: string|null}>
     */
    #[Locked]
    public array $patients = [];

    /**
     * Find the locally stored patients by the name and birth date.
     *
     * @return void
     */
    public function search(): void
    {
        try {
            $validated = $this->form->validate();
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return;
        }

        $this->patients = Person::identifiedBy(
            $validated['firstName'],
            $validated['lastName'],
            convertToYmd($validated['birthDate']),
        )
            ->with('names')
            ->get()
            ->map(static fn(Person $person): array => [
                'id' => $person->id,
                'name' => $person->fullName,
                'birthDate' => $person->birthDate,
            ])
            ->all();

        if ($this->patients === []) {
            Session::flash('error', __('patients.nobody_found') . '. ' . __('patients.try_change_search_parameters'));
        }
    }

    public function render(): View
    {
        return view('livewire.care-plan.care-plan-patient-search');
    }
}
