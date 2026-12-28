<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Classes\eHealth\Api\Responses\Collections\DrugDetails;
use App\Classes\eHealth\Api\Responses\Collections\DrugGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\Drug\Prescribed;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\CarePlan\Activity\Forms\CarePlanMedicationActivityForm;
use App\Models\CarePlan;
use App\Services\Dictionary\MedicationProgramPicker;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Drawer of the draft of an activity requesting a medication.
 */
class CarePlanMedicationActivity extends CarePlanActivityFormComponent
{
    /**
     * Number of medications shown for a search query.
     */
    protected const int FOUND_MEDICATIONS_LIMIT = 20;

    public CarePlanMedicationActivityForm $form;

    /**
     * Name of the ingredient the medication is searched by.
     *
     * @var string
     */
    public string $medicationQuery = '';

    /**
     * Whether the found medications answer the current query.
     *
     * @var bool
     */
    #[Locked]
    public bool $isMedicationSearched = false;

    /**
     * Medications found by the query, see the properties of Prescribed.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $foundMedications = [];

    /**
     * Requested medication, see the properties of Prescribed; null until it is loaded.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $medication = null;

    /**
     * Events of the care plan pages.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'create-care-plan-medication-activity' => 'create',
        'edit-care-plan-medication-activity' => 'edit',
    ];

    /**
     * {@inheritDoc}
     * Prescription medications without a program of their own are planned under the default one.
     */
    #[Computed]
    public function programs(): array
    {
        $programs = dictionary()->medicalPrograms()->where('type', MedicalProgramType::MEDICATION->value);

        return [
            MedicationProgramPicker::DEFAULT_ID => __('care-plan.prescription_medication'),
            ...MedicationProgramPicker::forCurrentUser($programs)
                ->where('id', '!=', MedicationProgramPicker::DEFAULT_ID)
                ->pluck('name', 'id')
                ->all(),
        ];
    }

    /**
     * Find the medications of the medical program by the name of an ingredient.
     *
     * @return void
     */
    public function searchMedications(): void
    {
        $this->reset('foundMedications', 'isMedicationSearched');

        if (mb_strlen(trim($this->medicationQuery)) < 3) {
            Session::flash('error', __('medication-requests.query_too_short'));

            return;
        }

        $medications = $this->fetchMedications([
            'innm_name' => trim($this->medicationQuery),
            'page_size' => self::FOUND_MEDICATIONS_LIMIT,
        ]);

        if ($medications !== null) {
            $this->isMedicationSearched = true;
            $this->foundMedications = $medications->toBase()->map($this->prescribed(...))->all();
        }
    }

    /**
     * Request the medication found by the query.
     *
     * @param  string  $medicationId
     * @return void
     */
    public function selectMedication(string $medicationId): void
    {
        $medication = array_find($this->foundMedications, static fn(array $found): bool => $found['uuid'] === $medicationId);

        if ($medication === null) {
            Session::flash('error', __('care-plan.medication_not_available_for_program'));

            return;
        }

        $this->medication = $medication;
        $this->form->fillMedication($medication);
        $this->reset('medicationQuery', 'foundMedications', 'isMedicationSearched');
        $this->resetValidation();
    }

    /**
     * Choose the medication anew under another medical program.
     *
     * @return void
     */
    public function updatedFormProgramId(): void
    {
        $this->reset('medication', 'foundMedications', 'isMedicationSearched');
        $this->form->clearMedication();
        $this->resetValidation();
    }

    /**
     * Render the drawer.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-medication-activity');
    }

    /**
     * {@inheritDoc}
     */
    protected function draftForm(): CarePlanMedicationActivityForm
    {
        return $this->form;
    }

    /**
     * {@inheritDoc}
     */
    protected function resetDraft(): void
    {
        parent::resetDraft();

        $this->reset('medicationQuery', 'foundMedications', 'isMedicationSearched', 'medication');
    }

    /**
     * Load the name, the unit and the packages of the requested medication from eHealth.
     *
     * @return void
     */
    protected function loadProduct(): void
    {
        $medication = $this->fetchMedications(['innm_dosage_id' => $this->form->productId])
            ?->first(fn(DrugDetails $details): bool => $details->get('id') === $this->form->productId);

        if ($medication !== null) {
            $this->medication = $this->prescribed($medication);
            $this->form->quantityCode = $this->medication['unit'];
        } elseif (!Session::has('error')) {
            Session::flash('error', __('care-plan.medication_not_available_for_program'));
        }
    }

    /**
     * {@inheritDoc}
     * The medication is requested from eHealth again when it could not be loaded with the draft.
     */
    protected function rulesForStoring(CarePlan $carePlan): array
    {
        if ($this->medication === null && $this->form->productId !== '') {
            $this->loadProduct();
        }

        return array_merge_recursive(parent::rulesForStoring($carePlan), $this->form->rulesForMedication($this->medication));
    }

    /**
     * Get medications of the chosen medical program care plan activities can request, null when eHealth does not return them.
     *
     * @param  array<string, mixed>  $filters
     * @return DrugGetMany|null
     */
    protected function fetchMedications(array $filters): ?DrugGetMany
    {
        try {
            return EHealth::drug()->getMany([
                ...$filters,
                'medical_program_id' => $this->form->programId,
                'care_plan_activity_allowed' => 'true',
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting medications', __('medication-requests.medications_unavailable'));
        } catch (ValidationException) {
            Session::flash('error', __('medication-requests.medications_unavailable'));
        }

        return null;
    }

    /**
     * Values the quantity of the medication is limited by.
     *
     * @param  DrugDetails  $details
     * @return array<string, mixed>
     */
    protected function prescribed(DrugDetails $details): array
    {
        return get_object_vars(objectMapper()->map($details, Prescribed::class));
    }
}
