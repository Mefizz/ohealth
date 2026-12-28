<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Dto\CarePlanActivity\DraftForm as DraftFormData;
use App\Dto\CarePlanActivity\Ground;
use App\Dto\CarePlanActivity\Model as CarePlanActivityData;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Enums\ResourceType;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityDraftForm;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Condition;
use App\Models\MedicalEvents\Sql\DiagnosticReport;
use App\Models\MedicalEvents\Sql\Observation;
use App\Repositories\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Throwable;

/**
 * Drawer creating the draft of an activity and editing it. The kinds of activities differ in the products they request.
 */
abstract class CarePlanActivityFormComponent extends CarePlanActivityDraftComponent
{
    public bool $showDrawer = false;

    /**
     * Form of the draft.
     *
     * @return CarePlanActivityDraftForm
     */
    abstract protected function draftForm(): CarePlanActivityDraftForm;

    /**
     * Load the data of the requested product that is not stored with the draft.
     *
     * @return void
     */
    abstract protected function loadProduct(): void;

    /**
     * Medical programs of the kind of the activity the user can plan it under.
     *
     * @return array<string, string> Names by the IDs
     */
    abstract public function programs(): array;

    /**
     * Medical records of the patient the activity can be planned because of, by their resource types.
     *
     * @return array<string, array<string, Ground>>
     */
    #[Computed]
    public function reasons(): array
    {
        $personId = CarePlan::whereKey($this->carePlanId)->value('person_id');

        return array_map(
            static fn(Collection $records): array => $records
                ->map(static fn(Model $record): Ground => objectMapper()->map($record, Ground::class))
                ->keyBy('uuid')
                ->all(),
            [
                ResourceType::CONDITION->value => Condition::wherePersonId($personId)->with('code.coding.icd10')->get(),
                ResourceType::DIAGNOSTIC_REPORT->value => DiagnosticReport::wherePersonId($personId)->with('code')->get(),
                ResourceType::OBSERVATION->value => Observation::wherePersonId($personId)->with('code')->get(),
            ],
        );
    }

    /**
     * Open the drawer for a new activity of the care plan.
     *
     * @return void
     */
    public function create(): void
    {
        $carePlan = $this->findCarePlan();

        if ($carePlan === null) {
            return;
        }

        $author = Auth::user()->getCarePlanWriterEmployee($carePlan->termsOfServiceCode());

        if ($author === null) {
            Session::flash('error', __('care-plan.activity_draft_unavailable'));

            return;
        }

        $this->resetDraft();
        $this->draftForm()->uuid = Str::uuid()->toString();
        $this->draftForm()->authorUuid = $author->uuid;
        $this->draftForm()->useCarePlan($carePlan);
        $this->draftForm()->fillDefaultPeriod();
        $this->showDrawer = true;
    }

    /**
     * Open the drawer with the stored draft.
     *
     * @param  int  $activityId
     * @return void
     */
    public function edit(int $activityId): void
    {
        $activity = $this->findDraft($activityId)?->loadMissing([...CarePlanActivity::DETAIL_RELATIONS, 'carePlan']);

        if ($activity === null || $activity->resolvedKind() !== $this->draftForm()->activityKind()->value) {
            return;
        }

        $this->resetDraft();
        $this->activityId = $activity->id;
        $this->draftForm()->fill(objectMapper()->map($activity, DraftFormData::class));
        $this->draftForm()->useCarePlan($activity->carePlan);
        $this->loadProduct();
        $this->showDrawer = true;
    }

    /**
     * Add the medical record to the grounds of the activity.
     *
     * @param  string  $type
     * @param  string  $uuid
     * @return void
     */
    public function addReason(string $type, string $uuid): void
    {
        $reason = ['uuid' => $uuid, 'type' => $type];

        if (isset($this->reasons[$type][$uuid]) && !in_array($reason, $this->draftForm()->reasonReference, true)) {
            $this->draftForm()->reasonReference[] = $reason;
            $this->resetValidation('form.reasonReference');
        }
    }

    /**
     * Remove the medical record from the grounds of the activity.
     *
     * @param  string  $uuid
     * @return void
     */
    public function removeReason(string $uuid): void
    {
        $this->draftForm()->reasonReference = array_values(array_filter(
            $this->draftForm()->reasonReference,
            static fn(array $reason): bool => $reason['uuid'] !== $uuid,
        ));
    }

    /**
     * Validate the form and keep the activity as a local draft.
     *
     * @return void
     * @throws ValidationException
     */
    public function save(): void
    {
        if ($this->storeDraft() !== null) {
            $this->showDrawer = false;
            Session::flash('success', __('care-plan.activity_draft_saved'));
            $this->dispatch('care-plan-activity-updated');
        }
    }

    /**
     * Store the draft and hand it over to the signing.
     *
     * @return void
     * @throws ValidationException
     */
    public function prepareSignature(): void
    {
        $activity = $this->storeDraft();

        if ($activity !== null) {
            $this->showDrawer = false;
            $this->dispatch('care-plan-activity-updated');
            $this->dispatch('sign-care-plan-activity', activityId: $activity->id);
        }
    }

    /**
     * Active medical programs of the type the user can plan activities under.
     *
     * @param  MedicalProgramType  $type
     * @return array<string, string> Names by the IDs
     */
    protected function programsOfType(MedicalProgramType $type): array
    {
        $user = Auth::user();
        $roles = $user->allowedRoles;
        $specialities = $user->getMainSpeciality(legalEntity());

        return dictionary()->medicalPrograms()
            ->where('is_active', true)
            ->where('type', $type->value)
            ->filter(static function (array $program) use ($roles, $specialities): bool {
                $settings = $program['medical_program_settings'] ?? [];
                $employeeTypes = $settings['employee_types_to_create_request'] ?? [];
                $allowedSpecialities = $settings['speciality_types_care_plan_activity_allowed']
                    ?? ($settings['speciality_types_request_allowed'] ?? ($settings['speciality_types_allowed'] ?? []));

                return ($employeeTypes === [] || $roles->intersect($employeeTypes)->isNotEmpty())
                    && ($allowedSpecialities === [] || $specialities->intersect($allowedSpecialities)->isNotEmpty());
            })
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Forget the previous draft along with its errors.
     *
     * @return void
     */
    protected function resetDraft(): void
    {
        $this->reset('activityId', 'showDrawer');
        $this->draftForm()->reset();
        $this->resetValidation();
    }

    /**
     * Find the care plan the user can add activities to. The user is told when there is no such care plan.
     *
     * @return CarePlan|null
     */
    protected function findCarePlan(): ?CarePlan
    {
        $carePlan = CarePlan::activitiesManageableBy(Auth::user(), legalEntity())->find($this->carePlanId);

        if ($carePlan === null) {
            Session::flash('error', __('care-plan.activity_draft_unavailable'));
            $this->dispatch('care-plan-activity-updated');
        }

        return $carePlan;
    }

    /**
     * Rules for keeping the draft under the care plan.
     *
     * @param  CarePlan  $carePlan
     * @return array
     */
    protected function rulesForStoring(CarePlan $carePlan): array
    {
        return $this->draftForm()->rulesForStoring($carePlan, array_keys($this->programs()));
    }

    /**
     * Validate the form and store the draft, null when the draft can no longer be changed.
     *
     * @return CarePlanActivity|null
     * @throws ValidationException
     */
    protected function storeDraft(): ?CarePlanActivity
    {
        $carePlan = $this->findCarePlan();

        if ($carePlan === null) {
            return null;
        }

        $activity = $this->activityId === null
            ? new CarePlanActivity([
                'care_plan_id' => $carePlan->id,
                'author_id' => Employee::whereUuid($this->draftForm()->authorUuid)->value('id'),
            ])
            : $this->findDraft($this->activityId);

        if ($activity === null) {
            return null;
        }

        $this->draftForm()->useCarePlan($carePlan);
        $this->draftForm()->validate($this->rulesForStoring($carePlan));

        try {
            $activity = Repository::carePlanActivity()->save(
                objectMapper()->map($this->draftForm(), CarePlanActivityData::class),
                $activity,
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store the draft of an activity', __('care-plan.unexpected_error'));

            return null;
        }

        $this->activityId = $activity->id;

        return $activity;
    }
}
