<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\DrugDetails;
use App\Classes\eHealth\Api\Responses\Collections\DrugGetMany;
use App\Classes\eHealth\EHealth;
use App\Dto\Drug\Prescribed;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\ClinicalRequest\ClinicalRequestComponent;
use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm as Form;
use App\Models\CarePlanActivity;
use App\Models\Division;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Repositories\MedicalEvents\MedicalEventsRequestStatuses;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Services\Dictionary\MedicationProgramPicker;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Form of a prescription issued in a finished encounter, either separately or under a care plan. Shared by the pages
 * creating the draft and editing it.
 */
abstract class EncounterMedicationRequestRequestComponent extends ClinicalRequestComponent
{
    /**
     * Number of medications shown for a search query.
     */
    protected const int FOUND_MEDICATIONS_LIMIT = 20;

    public Form $form;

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
    public bool $isMedicationSearched = false;

    /**
     * Medications found by the query, see the properties of Prescribed.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $foundMedications = [];

    /**
     * Prescribed medication with its limits, see the properties of Prescribed; null until it is loaded.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $medication = null;

    /**
     * Daily amount of the care plan activity, null when it sets none.
     *
     * @var float|null
     */
    #[Locked]
    public ?float $plannedDailyAmount = null;

    /**
     * Store the request mapped from the form as a draft, null when the draft can no longer be changed.
     *
     * @return MedicationRequestRequest|null
     * @throws Throwable
     */
    abstract protected function storeMedicationRequest(): ?MedicationRequestRequest;

    /**
     * Validate the form and keep the request as a local draft.
     *
     * @return void
     */
    abstract public function save(): void;

    /**
     * Store the draft and get it ready to be signed.
     *
     * @return void
     */
    abstract public function prepareSignature(): void;

    /**
     * Active medical programs the user can prescribe under, except for the default one.
     *
     * @return list<array{id: string, name: string}>
     */
    #[Computed]
    public function programs(): array
    {
        $programs = dictionary()->medicalPrograms()
            ->where('type', MedicalProgramType::MEDICATION->value)
            ->where('id', '!=', MedicationProgramPicker::DEFAULT_ID)
            ->filter(static fn(array $program): bool => $program['medication_request_allowed'] ?? true);

        return MedicationProgramPicker::forCurrentUser($programs)
            ->map(static fn(array $program): array => ['id' => $program['id'], 'name' => $program['name']])
            ->values()
            ->all();
    }

    /**
     * Quantities the medication can be prescribed in, empty when the quantity is entered.
     *
     * @return list<float>
     */
    #[Computed]
    public function quantityOptions(): array
    {
        return $this->form->quantityOptions($this->medication, $this->remainingQuantity);
    }

    /**
     * Warnings about the daily dose the doctor has to confirm.
     *
     * @return list<string>
     */
    #[Computed]
    public function doseWarnings(): array
    {
        return $this->form->doseWarnings($this->medication, $this->plannedDailyAmount);
    }

    /**
     * A prescription is created in eHealth before it is signed, so its activity has to be there already.
     *
     * @return bool
     */
    #[Computed]
    public function isNewActivityAllowed(): bool
    {
        return false;
    }

    /**
     * Find the medications the medical program allows to prescribe by the name of an ingredient.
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
     * Prescribe the medication found by the query.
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
     * Get the limits of the medication, which are not stored with the draft.
     *
     * @return void
     */
    public function loadMedication(): void
    {
        if ($this->form->medicationId === '') {
            return;
        }

        $medication = $this->fetchMedications(['innm_dosage_id' => $this->form->medicationId])
            ?->first(fn(DrugDetails $details): bool => $details->get('id') === $this->form->medicationId);

        if ($medication !== null) {
            $this->medication = $this->prescribed($medication);
            $this->form->medicationName = $this->medication['name'];
            $this->form->quantityCode = $this->medication['unit'];
            $this->form->containerUnit = $this->medication['containerUnit'];
        } elseif (!Session::has('error')) {
            Session::flash('error', __('care-plan.medication_not_available_for_program'));
        }
    }

    /**
     * Choose the medication anew under another medical program, since every program has its own medications.
     *
     * @return void
     */
    public function updatedFormProgramId(): void
    {
        parent::updatedFormProgramId();

        $this->medication = null;
        $this->reset('foundMedications', 'isMedicationSearched');
        $this->form->reset('medicationId', 'medicationName', 'quantityCode', 'quantity', 'containerVolume', 'containerUnit');
        $this->resetValidation();
        $this->isDiagnosisAllowed();
    }

    /**
     * Recalculate the end of the course.
     *
     * @return void
     */
    public function updatedFormStartedAt(): void
    {
        $this->form->fillCourseEnd();
    }

    /**
     * Recalculate the end of the course.
     *
     * @return void
     */
    public function updatedFormDurationDays(): void
    {
        $this->form->fillCourseEnd();
    }

    /**
     * Ask the doctor to confirm the changed daily dose again.
     *
     * @return void
     */
    public function updatedFormMaxDosePerPeriod(): void
    {
        $this->form->isDoseExcessConfirmed = false;
    }

    /**
     * Tell the user how to change the phone number the patient has not confirmed.
     *
     * @return void
     */
    public function refusePhoneNumber(): void
    {
        Session::flash('error', __('medication-requests.phone_not_confirmed'));
    }

    /**
     * {@inheritDoc}
     */
    protected function documentAbility(): string
    {
        return 'createMedicationRequest';
    }

    /**
     * Form of the draft.
     *
     * @return Form
     */
    protected function draftForm(): Form
    {
        return $this->form;
    }

    /**
     * {@inheritDoc}
     * A prescription is issued on the day the encounter is finished.
     */
    protected function eligibleEncounters(): Builder
    {
        $today = CarbonImmutable::today(config('app.timezone'));

        return parent::eligibleEncounters()->whereHas(
            'period',
            static fn(Builder $period): Builder => $period
                ->where('end', '>=', $today->utc()->toDateTimeString())
                ->where('end', '<', $today->addDay()->utc()->toDateTimeString()),
        );
    }

    /**
     * {@inheritDoc}
     * The division is sent along with the author.
     */
    protected function loadRequester(?Encounter $encounter): void
    {
        parent::loadRequester($encounter);

        $this->form->divisionUuid = (string) Division::whereKey($this->divisionId)->value('uuid');
    }

    /**
     * Prescribe the medication of the chosen activity.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function fillFromActivity(CarePlanActivity $activity): void
    {
        $this->plannedDailyAmount = $this->dailyAmount($activity);
        $this->form->programId = (string) $activity->programUuid();
        $this->form->medicationId = (string) $activity->productUuid();
        $this->form->medicationName = (string) $activity->productReferenceIdentifier?->displayValue;
        $this->form->reset('quantity', 'containerVolume', 'isDoseExcessConfirmed');
        $this->medication = null;
        $this->loadMedication();
    }

    /**
     * {@inheritDoc}
     */
    protected function restoreActivity(): void
    {
        parent::restoreActivity();

        $activity = $this->activityId === '' ? null : CarePlanActivity::find((int) $this->activityId);
        $this->plannedDailyAmount = $activity === null ? null : $this->dailyAmount($activity);
    }

    /**
     * {@inheritDoc}
     */
    protected function clearActivity(): void
    {
        parent::clearActivity();

        $this->plannedDailyAmount = null;
    }

    /**
     * Quantity of the activity taken by its other prescriptions, drafts included.
     *
     * @param  CarePlanActivity  $activity
     * @return float
     */
    protected function issuedQuantity(CarePlanActivity $activity): float
    {
        return MedicalEventsRepository::medicationRequest()->issuedCarePlanQuantity(
            $activity->uuid,
            MedicalEventsRequestStatuses::EXCLUDED_FROM_RESERVED_SUM,
            $this->form->uuid === '' ? null : $this->form->uuid,
        );
    }

    /**
     * Daily amount of the activity, null when it sets none.
     *
     * @param  CarePlanActivity  $activity
     * @return float|null
     */
    protected function dailyAmount(CarePlanActivity $activity): ?float
    {
        $amount = (float) ($activity->dailyAmountQuantity?->value ?? $activity->dailyAmount);

        return $amount > 0 ? $amount : null;
    }

    /**
     * Get medications of the chosen medical program, null when eHealth does not return them.
     *
     * @param  array<string, mixed>  $filters
     * @return DrugGetMany|null
     */
    protected function fetchMedications(array $filters): ?DrugGetMany
    {
        try {
            return EHealth::drug()->getMany([
                ...$filters,
                'medical_program_id' => $this->form->effectiveProgramId(),
                'medication_request_allowed' => 'true',
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting medications', __('medication-requests.medications_unavailable'));
        } catch (ValidationException $exception) {
            $this->handleOperationErrors(
                $exception,
                'Medications returned by eHealth are not valid',
                __('medication-requests.medications_unavailable'),
            );
        }

        return null;
    }

    /**
     * Values a prescription of the medication is limited by.
     *
     * @param  DrugDetails  $details
     * @return array<string, mixed>
     */
    protected function prescribed(DrugDetails $details): array
    {
        return get_object_vars(objectMapper()->map($details, Prescribed::class));
    }

    /**
     * Whether the medical program covers the primary diagnosis of the encounter, flashing the reason when it does not.
     *
     * @return bool
     */
    protected function isDiagnosisAllowed(): bool
    {
        $program = dictionary()->medicalPrograms()->firstWhere('id', $this->form->programId);
        $encounter = $this->resolveEncounterModelForStandalone();

        if ($program === null || $encounter === null || MedicationProgramPicker::matchesDiagnosis($program, [])) {
            return true;
        }

        $codings = MedicalEventsRepository::encounter()->primaryDiagnosisConditions($encounter)
            ->flatMap(static fn($condition) => $condition->code?->coding ?? [])
            ->map(static fn($coding): array => ['system' => $coding->system, 'code' => $coding->code])
            ->all();

        if (MedicationProgramPicker::matchesDiagnosis($program, $codings)) {
            return true;
        }

        $this->addError('form.programId', __('medication-programs.diagnosis_mismatch'));
        Session::flash('error', __('medication-programs.diagnosis_mismatch'));

        return false;
    }

    /**
     * Rules the form has to meet to be stored as a draft.
     *
     * @param  CarePlanActivity|null  $activity  Activity the prescription is based on
     * @return array
     */
    protected function rulesForStoring(?CarePlanActivity $activity): array
    {
        $rules = $this->form->rulesForStoring(
            array_column($this->programs, 'id'),
            $this->medication,
            $this->remainingQuantity,
            $this->doseWarnings !== [],
        );

        return $activity === null ? $rules : [...$rules, ...$this->form->rulesForActivity($activity)];
    }

    /**
     * Validate the form and store the draft, flashing the reason when it is not stored.
     *
     * @return MedicationRequestRequest|null
     */
    protected function storeDraft(): ?MedicationRequestRequest
    {
        $activity = $this->isInCarePlan ? $this->findActivity() : null;

        if ($this->isInCarePlan && $activity === null) {
            Session::flash('error', __('referrals.activity_required'));

            return null;
        }

        if ($this->medication === null) {
            $this->loadMedication();
        }

        if ($this->medication === null) {
            Session::flash('error', $this->form->medicationId === ''
                ? __('medication-requests.medication_required')
                : __('medication-requests.medications_unavailable'));

            return null;
        }

        $this->remainingQuantity = $activity === null ? null : $this->remainingQuantity($activity);
        $this->form->fillCourseEnd();
        $this->form->isDoseExcessConfirmed = $this->form->isDoseExcessConfirmed && $this->doseWarnings !== [];

        if (!$this->isDiagnosisAllowed()) {
            return null;
        }

        try {
            $this->form->validateWithCourse($this->rulesForStoring($activity), $this->medication['packageQuantities']);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }

        try {
            $request = $this->storeMedicationRequest();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store medication request draft');

            return null;
        }

        if ($request === null) {
            Session::flash('error', __('medication-requests.draft_not_editable'));
        }

        return $request;
    }

    /**
     * Render the form of the prescription.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request-request.medication-request-request-form');
    }
}
