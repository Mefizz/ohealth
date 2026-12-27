<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Dto\CarePlan\Form as FormData;
use App\Models\CarePlan;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * Edits a local draft of a care plan, which has not been submitted to eHealth or was rejected by it.
 */
class CarePlanEdit extends BaseCarePlanComponent
{
    /**
     * Local ID of the draft.
     *
     * @var int
     */
    #[Locked]
    public int $carePlanId;

    /**
     * Request-scoped memoized model of the draft.
     *
     * @var CarePlan|null
     */
    protected ?CarePlan $carePlanModel = null;

    /**
     * Bind the draft being edited and the patient it is for.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  CarePlan|null  $carePlan
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?CarePlan $carePlan = null,
    ): void {
        $this->carePlanModel = $carePlan;
        $this->carePlanId = $carePlan->id;

        parent::mount($legalEntity, $carePlan->person);
    }

    /**
     * Load the dictionaries and fill the form with the stored draft.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        $this->getDictionary();

        $carePlan = $this->carePlan()->load([
            'encounter',
            'categoryConcept.coding',
            'effectivePeriod',
            'contributors',
            'supportingInfoReferences.type.coding',
        ]);

        $this->fillFromEncounter($carePlan->encounter);
        $this->form->fill(objectMapper()->map($carePlan, FormData::class));

        $this->form->episodes = $this->labelEpisodes($this->form->episodes);
        $this->form->medicalRecords = $this->labelReferences($this->form->medicalRecords);
    }

    /**
     * Validate the form and keep the changes of the draft locally.
     *
     * @return void
     */
    public function save(): void
    {
        if ($this->validateForm($this->rulesForStoring()) === null) {
            return;
        }

        try {
            $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan draft');

            return;
        }

        Session::flash('success', __('care-plan.draft_updated'));
    }

    /**
     * Delete the draft and get back to the encounter it is based on.
     *
     * @return void
     */
    public function deleteDraft(): void
    {
        try {
            Repository::carePlan()->deleteDraft($this->carePlan());
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to delete care plan draft');

            return;
        }

        Session::flash('success', __('care-plan.draft_deleted'));

        $this->redirectRoute(
            'persons.encounters.package.show',
            [legalEntity(), $this->personId, $this->encounterId],
            navigate: true,
        );
    }

    /**
     * Draft being edited.
     *
     * @return CarePlan
     */
    protected function carePlan(): CarePlan
    {
        return $this->carePlanModel ??= CarePlan::findOrFail($this->carePlanId);
    }

    /**
     * Attached episodes with the name and the date shown in the list.
     * An episode that can no longer be attached is listed by its UUID, so the user sees which one to remove.
     *
     * @param  list<array{uuid: string}>  $episodes
     * @return list<array{uuid: string, name: string, date: string}>
     */
    protected function labelEpisodes(array $episodes): array
    {
        $availableEpisodes = array_column($this->availableEpisodes, null, 'uuid');

        return array_map(
            static fn(array $episode): array => $availableEpisodes[$episode['uuid']] ?? $episode,
            $this->labelReferences($episodes),
        );
    }

    /**
     * Attached references listed by the UUID of the resource.
     *
     * @param  list<array{uuid: string}>  $references
     * @return list<array{uuid: string, name: string, date: string}>
     */
    protected function labelReferences(array $references): array
    {
        return array_map(
            static fn(array $reference): array => [...$reference, 'name' => $reference['uuid'], 'date' => '-'],
            $references,
        );
    }

    public function render(): View
    {
        return view('livewire.care-plan.care-plan-edit');
    }
}
