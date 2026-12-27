<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\CarePlanActivity\EhealthComplete as EhealthCompleteData;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityCompletionForm;
use App\Models\CarePlanActivity;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;

/**
 * Completion of an activity with its outcome, which eHealth accepts without a signature.
 */
class CarePlanActivityCompletion extends CarePlanActivityStatusComponent
{
    public CarePlanActivityCompletionForm $form;

    public bool $showCompletionModal = false;

    /**
     * Reasons of the completion, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function reasons(): array
    {
        return dictionary()->basics()
            ->byName(CarePlanActivityCompletionForm::REASON_DICTIONARY)
            ->asCodeDescription()
            ->all();
    }

    /**
     * Outcomes of the activity, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function outcomes(): array
    {
        return dictionary()->basics()
            ->byName(CarePlanActivityCompletionForm::OUTCOME_DICTIONARY)
            ->asCodeDescription()
            ->all();
    }

    /**
     * Open the completion modal for the activity.
     *
     * @param  int  $activityId
     * @return void
     */
    #[On('complete-care-plan-activity')]
    public function open(int $activityId): void
    {
        $activity = $this->findClosableActivity($activityId);

        if ($activity === null) {
            return;
        }

        $this->activityId = $activity->id;
        $this->form->reset('statusReason', 'outcome');
        $this->resetValidation();
        $this->showCompletionModal = true;
    }

    /**
     * Submit the completion with the selected reason and outcome.
     *
     * @return void
     * @throws ValidationException
     */
    public function complete(): void
    {
        $this->form->validate();
        $this->showCompletionModal = false;

        $activity = $this->findClosableActivity((int) $this->activityId);

        if ($activity === null) {
            return;
        }

        $payload = objectMapper()->map($this->form, EhealthCompleteData::class)->toArray();

        $this->submitStatus(
            $activity,
            [
                'status' => CarePlanActivity::STATUS_COMPLETED,
                'statusReason' => $payload['detail']['status_reason'],
                'outcomeCodeableConcept' => $payload['outcome_codeable_concept'],
            ],
            static fn(): EHealthResponse => EHealth::carePlanActivity()->complete(
                $activity->carePlan->person->uuid,
                $activity->carePlan->uuid,
                $activity->uuid,
                $payload,
            ),
        );
        $this->dispatch('care-plan-activity-updated');
    }

    /**
     * Render the completion modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-activity-completion');
    }
}
