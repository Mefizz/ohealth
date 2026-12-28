<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequestRequest;

use App\Models\CarePlanActivity;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Creates a draft of a prescription from the patient page, where the user chooses the encounter it is issued in.
 */
class PatientMedicationRequestRequestCreate extends EncounterMedicationRequestRequestCreate
{
    /**
     * Local ID of the care plan activity the page is opened for, empty when it is not opened from a care plan.
     *
     * @var string
     */
    #[Url(as: 'activity')]
    public string $plannedActivityId = '';

    /**
     * Base the prescription on the activity the page is opened for, in the only encounter it can be issued in.
     *
     * @return void
     */
    public function loadPage(): void
    {
        $encounters = $this->encounters;

        if (count($encounters) === 1) {
            $this->selectedEncounterId = (string) $encounters[0]['id'];
            $this->updatedSelectedEncounterId();
        }

        $activity = CarePlanActivity::whereIn('care_plan_id', $this->eligibleCarePlans()->select('id'))
            ->with('kindConcept.coding')
            ->find((int) $this->plannedActivityId);

        if ($activity === null || !$this->isActivityEligible($activity)) {
            Session::flash('error', __('referrals.activity_required'));

            return;
        }

        $this->isInCarePlan = true;
        $this->carePlanId = (string) $activity->carePlanId;
        $this->activityId = (string) $activity->id;
        $this->updatedActivityId();
    }

    /**
     * The encounter is chosen on the page.
     *
     * @return bool
     */
    protected function isEncounterOptional(): bool
    {
        return true;
    }

    /**
     * Page the user gets back to: the encounter once it is chosen, the prescriptions of the patient before that.
     *
     * @return string
     */
    #[Computed]
    public function encounterUrl(): string
    {
        return $this->encounterId === null
            ? route('persons.medication-requests', ['legalEntity' => $this->legalEntityId, 'person' => $this->personId])
            : parent::encounterUrl();
    }
}
