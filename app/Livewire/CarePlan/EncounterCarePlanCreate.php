<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Models\CarePlan;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Models\Preperson;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates a care plan based on a finished encounter of the patient.
 */
class EncounterCarePlanCreate extends BaseCarePlanComponent
{
    /**
     * Request-scoped model of the encounter the care plan is based on.
     *
     * @var Encounter|null
     */
    protected ?Encounter $encounterModel = null;

    /**
     * Bind the route models.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @param  Preperson|null  $preperson
     * @param  Encounter|null  $encounter
     * @return void
     */
    public function mount(
        LegalEntity $legalEntity,
        ?Person $person = null,
        ?Preperson $preperson = null,
        ?Encounter $encounter = null,
    ): void {
        $this->encounterModel = $encounter;

        parent::mount($legalEntity, $person, $preperson);
    }

    /**
     * Load the dictionaries and fill the form from the encounter, starting the care plan now by default.
     * The only allowed category is selected, while among several the user chooses.
     * The episode of the encounter is attached as supporting info.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        $this->getDictionary();
        $this->fillFromEncounter($this->encounterModel);

        $this->form->uuid = Str::uuid()->toString();
        $this->form->title = __('care-plan.default_title', ['date' => $this->formatDate($this->encounterModel->period?->start)]);
        $this->form->periodStart = now()->format(config('app.date_format'));
        $this->form->periodStartTime = now()->format('H:i');

        if (count($this->form->allowedCategories) === 1) {
            $this->form->category = $this->form->allowedCategories[0];
        }

        $this->form->episodes = array_values(
            array_filter($this->availableEpisodes, fn(array $episode): bool => $episode['uuid'] === $this->encounterEpisodeUuid),
        );
    }

    /**
     * Validate the form and keep the care plan as a local draft.
     *
     * @return void
     */
    public function save(): void
    {
        if ($this->validateForm($this->rulesForStoring()) === null) {
            return;
        }

        try {
            $carePlan = $this->storeCarePlan();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store care plan draft');

            return;
        }

        Session::flash('success', __('care-plan.draft_saved'));

        $this->redirectRoute('care-plans.edit', [legalEntity(), $carePlan->id], navigate: true);
    }

    /**
     * New care plan of the patient managed by the current legal entity.
     *
     * @return CarePlan
     */
    protected function carePlan(): CarePlan
    {
        return new CarePlan([
            'person_id' => $this->personId,
            'legal_entity_id' => legalEntity()->id,
            'encounter_id' => $this->encounterId,
        ]);
    }

    public function render(): View
    {
        return view('livewire.care-plan.encounter-care-plan-create');
    }
}
