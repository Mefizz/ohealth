<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Models\CarePlan;
use App\Repositories\Repository;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

class CarePlanShow extends CarePlanComponent
{
    #[Locked]
    public array $remotePlanDetails = [];

    /**
     * Whether the user is offered to request the access once the care plan is created.
     *
     * @var bool
     */
    #[Locked]
    public bool $activateAfterSubmission = false;

    public bool $showActivationPrompt = false;

    public function mount(CarePlan $carePlan): void
    {
        $snapshot = Repository::carePlan()->submissionForDisplay($carePlan->id);
        abort_unless($snapshot['plan'] instanceof CarePlan, 404);
        $this->bootCarePlan($snapshot['plan']);
        $this->planSubmission = $snapshot['submission'];
        $this->refreshDisplayedDetails();
        $this->activateAfterSubmission = true;
        $this->continuePlanActivation();
        if (Session::get('info') === __('care-plan.submission_pending')
            && in_array($this->planSubmission['status'], [JobStatus::PROCESSED->value, JobStatus::FAILED->value], true)) {
            Session::forget('info');
            Session::flash(
                $this->planSubmission['status'] === JobStatus::PROCESSED->value ? 'success' : 'error',
                $this->planSubmission['status'] === JobStatus::PROCESSED->value ? __('care-plan.submission_confirmed') : ($this->planSubmission['error'] ?: __('care-plan.submission_failed_edit_draft')),
            );
        }
    }

    #[On('submission-processed')]
    #[On('submission-rejected')]
    #[On('care-plan-submission-status-updated')]
    #[On('service-request-updated')]
    #[On('medication-request-updated')]
    #[On('care-plan-activity-updated')]
    public function checkPlanSubmissionStatus(): void
    {
        $repository = Repository::carePlan();
        $previousStatus = $this->planSubmission['status'] ?? null;
        $this->planSubmission = $repository->submissionState($this->carePlan);
        $this->refreshCarePlan();
        if ($previousStatus !== $this->planSubmission['status'] && $this->planSubmission['status'] === JobStatus::FAILED->value) {
            Session::flash('error', $this->planSubmission['error'] ?: __('care-plan.submission_failed_edit_draft'));
        } elseif ($previousStatus !== $this->planSubmission['status'] && $this->planSubmission['status'] === JobStatus::PROCESSED->value) {
            Session::flash('success', __('care-plan.submission_confirmed'));
        }
        $this->continuePlanActivation();
    }

    public function hydrate(): void
    {
        parent::hydrate();
        $this->checkPlanSubmissionStatus();
    }

    protected function renderCarePlan()
    {
        return view('livewire.care-plan.care-plan-show', [
            'addressConditions' => Repository::carePlan()->addressConditions($this->carePlan),
        ]);
    }

    protected function refreshCarePlan(): void
    {
        parent::refreshCarePlan();
        $this->planSubmission = Repository::carePlan()->submissionState($this->carePlan);
        $this->refreshDisplayedDetails();
    }

    /**
     * Offer to request the access when the created care plan has none.
     *
     * @return void
     */
    protected function continuePlanActivation(): void
    {
        if (!$this->activateAfterSubmission || !$this->canRequestPatientApproval || Session::get($this->activationPromptSessionKey(), false)) {
            return;
        }
        $this->activateAfterSubmission = false;
        $this->showActivationPrompt = true;
    }

    /**
     * Request the access to the created care plan.
     *
     * @return void
     */
    public function acceptPlanActivation(): void
    {
        Session::put($this->activationPromptSessionKey(), true);
        $this->showActivationPrompt = false;
        $this->dispatch('request-care-plan-approval');
    }

    /**
     * Leave the request for the access for later.
     *
     * @return void
     */
    public function dismissPlanActivation(): void
    {
        Session::put($this->activationPromptSessionKey(), true);
        $this->showActivationPrompt = false;
    }

    /**
     * Session key that keeps the user from being asked twice.
     *
     * @return string
     */
    protected function activationPromptSessionKey(): string
    {
        return 'care-plan.activation-prompt.' . $this->carePlan->id . '.' . ($this->planSubmission['id'] ?? 'imported');
    }

    /**
     * Load the details of the care plan shown as eHealth keeps them.
     *
     * @return void
     */
    protected function refreshDisplayedDetails(): void
    {
        $this->remotePlanDetails = [];

        if (!$this->carePlan->uuid || in_array(CarePlanStatus::fromStored($this->carePlan->status), [CarePlanStatus::PENDING, CarePlanStatus::DRAFT], true)) {
            return;
        }

        try {
            $this->remotePlanDetails = Repository::carePlan()->displayedDetails($this->carePlan, $this->dictionaries ?? []);
        } catch (Throwable $exception) {
            report($exception);
            Session::flash('error', __('device-requests.messages.plan_details_unavailable'));
        }
    }
}
