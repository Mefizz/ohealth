<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Dto\CarePlan\Model as CarePlanData;
use App\Enums\CarePlanStatus;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Models\CarePlan;
use App\Models\LegalEntity;
use App\Models\Preperson;
use App\Repositories\Repository;
use App\Services\MedicalEvents\Fhir;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Care plan edit page: changes a local draft that has not been sent to eHealth yet,
 * deletes it, or signs it and sends it to eHealth.
 */
class CarePlanEdit extends BaseCarePlanComponent
{
    /**
     * Local ID of the care plan being edited.
     *
     * @var int
     */
    #[Locked]
    public int $carePlanId;

    /**
     * Request-scoped care plan model, resolved again on every request instead of being kept in the public state.
     *
     * @var CarePlan|null
     */
    protected ?CarePlan $carePlanModel = null;

    /**
     * Check access again on every request, so a care plan the user may no longer view is not used.
     *
     * @return void
     */
    public function hydrate(): void
    {
        abort_unless(Auth::user()->can('view', $this->carePlan()), 404);
    }

    /**
     * Bind the care plan and fill the form with it, unless it is no longer a local draft.
     *
     * @param  LegalEntity  $legalEntity
     * @param  CarePlan|int|string|null  $carePlan
     * @param  Preperson|null  $preperson  Not used: the patient is taken from the care plan. Kept to match the parent signature.
     * @return void
     */
    public function mount(LegalEntity $legalEntity, $carePlan = null, ?Preperson $preperson = null): void
    {
        $bound = $carePlan ?? request()->route('carePlan');
        $repository = Repository::carePlan();
        $carePlan = $repository->findById($bound instanceof CarePlan ? $bound->id : (int) $bound);
        abort_if($carePlan === null, 404);
        $this->carePlanId = $carePlan->id;
        $this->carePlanModel = $carePlan;
        $this->authorize('view', $this->carePlan());
        $this->authorize('manage', $this->carePlan());
        if ($repository->hasPendingSubmission($this->carePlan()) || CarePlanStatus::fromStored($this->carePlan()->status) !== CarePlanStatus::DRAFT) {
            Session::flash('info', __('care-plan.cannot_edit_non_draft'));
            $this->redirectRoute('care-plans.show', [legalEntity(), $this->carePlanId], navigate: true);
            $this->skipRender();

            return;
        }
        $this->authorize('update', $this->carePlan());
        if ($this->carePlan()->requiresFhirImport()) {
            Session::flash('warning', __($this->carePlan()->status === CarePlanStatus::DRAFT->value ? 'care-plan.draft_backfill_required' : 'care-plan.full_sync_required'));
            $this->redirectRoute('care-plans.show', [legalEntity(), $this->carePlanId], navigate: true);
            $this->skipRender();

            return;
        }

        parent::mount($legalEntity, $this->carePlan()->person);
        $this->availableEpisodes = $repository->activeEpisodes($this->patient());
        $this->loadPatientAuthMethods($this->uuid);
        $this->loadAvailableEncounters();
        $this->loadDoctorsAndDictionaries();

        // TODO: the form is still filled by the legacy loop over Fhir::carePlan()->fromFhir(), not through a DTO.
        //  A follow-up PR maps the model to App\Dto\CarePlan\Form and fills the form with it, as EpisodeEdit does.
        $resource = $repository->getResource($this->carePlanId);
        $fields = Fhir::carePlan()->fromFhir($resource, ['timezone' => config('app.timezone'), 'dateFormat' => config('app.date_format')]);
        foreach ($fields as $field => $value) {
            if (property_exists($this->form, $field)) {
                $this->form->{$field} = $value ?? '';
            }
        }
        $this->form->uuid = $resource['id'];
        $this->form->episodes = $repository->resolveEpisodeLabels($this->form->episodes, $this->personId);
        $this->carePlanUuid = $resource['id'];
        $this->form->patient = $this->carePlan()->person->fullName ?? '';
        $this->form->medical_number = (string) ($this->carePlan()->encounterId ?? '');
        $this->synchronizeSystemFields();
        if ($this->carePlan()->encounter) {
            $this->diagnoses = $this->buildDiagnosesForUi($this->carePlan()->encounter);
        }
        $this->refreshCategoryOptions();
    }

    /**
     * Validate the form and keep the changes of the local draft.
     *
     * @return void
     */
    public function save(): void
    {
        if (!$this->guardPermission()) {
            return;
        }

        try {
            $this->storeLocally($this->prepareForm());
        } catch (ValidationException $exception) {
            $this->handleValidationFailed($exception);

            return;
        } catch (ClinicalStorageException $exception) {
            Session::flash('error', $exception->getMessage());

            return;
        }

        Session::flash('success', __('care-plan.draft_updated'));
        $this->redirectRoute('care-plans.edit', [legalEntity(), $this->carePlanId], navigate: true);
    }

    /**
     * Keep the changes the form holds in the local draft, mapped through the same DTO as a new draft.
     * Before sending, the draft must still be allowed for submission, e.g. not already sent.
     *
     * @param  array{personId: int, authorId: int, encounterId: int}  $ids  Local IDs resolved while preparing the form
     * @param  bool  $forSubmission  Whether the draft is stored to be sent to eHealth right away
     * @return CarePlan
     * @throws ClinicalStorageException
     */
    protected function storeLocally(array $ids, bool $forSubmission = false): CarePlan
    {
        $repository = Repository::carePlan();
        $repository->assertFhirStorageReady(beforeSubmission: $forSubmission);

        $carePlan = $this->carePlan();
        if ($forSubmission) {
            $repository->assertDraftSubmissionAllowed($carePlan);
        }

        // The author and the encounter can change with the form, and the model links them by local IDs
        $carePlan->fill(['author_id' => $ids['authorId'], 'encounter_id' => $ids['encounterId']]);
        $repository->updateDraft($carePlan, objectMapper()->map($this->form, CarePlanData::class));

        return $this->carePlanModel = $repository->findById($this->carePlanId);
    }

    /**
     * Error to flash when the user may not change this care plan, null when the action is allowed.
     *
     * @return string|null
     */
    protected function permissionError(): ?string
    {
        return Auth::user()?->can('update', $this->carePlan()) ? null : __('care-plan.no_permission_update');
    }

    /**
     * Delete the local draft and return to its encounter or to the patient's care plans.
     * Only drafts are deleted, a care plan sent to eHealth is kept.
     *
     * @return void
     */
    public function delete(): void
    {
        $repository = Repository::carePlan();

        if (Auth::user()->cannot('update', $this->carePlan())) {
            Session::flash('error', __('care-plan.no_permission_update'));

            return;
        }

        if ($repository->deleteDraft($this->carePlanId)) {
            Session::flash('success', __('care-plan.draft_deleted'));
        } else {
            Session::flash('error', __('care-plan.only_drafts_deletable'));
        }

        $encounter = $this->carePlan()->encounter;
        if ($encounter) {
            $this->redirectRoute('persons.encounters.package.show', [legalEntity(), $this->personId, $encounter->id], navigate: true);

            return;
        }

        $this->redirectRoute('persons.care-plans', [legalEntity(), $this->personId], navigate: true);
    }

    /**
     * Resolve the care plan being edited once per request.
     *
     * @return CarePlan
     */
    protected function carePlan(): CarePlan
    {
        return $this->carePlanModel ??= (Repository::carePlan()->findById($this->carePlanId) ?? abort(404));
    }

    /**
     * Render the care plan form shared with the create page; the view reads the care plan to offer deleting the draft.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.care-plan-create', ['carePlan' => $this->carePlan()]);
    }
}
