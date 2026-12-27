<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Repositories\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\On;
use Throwable;

/**
 * Deletion of the unsigned draft of an activity, which eHealth does not have yet.
 */
class CarePlanActivityDeletion extends CarePlanActivityDraftComponent
{
    public bool $showDeletionModal = false;

    /**
     * Ask to confirm the deletion of the draft.
     *
     * @param  int  $activityId
     * @return void
     */
    #[On('delete-care-plan-activity')]
    public function open(int $activityId): void
    {
        $this->activityId = $activityId;
        $this->showDeletionModal = true;
    }

    /**
     * Delete the draft unless some request is based on it.
     *
     * @return void
     */
    public function delete(): void
    {
        $this->showDeletionModal = false;

        $activity = $this->findDraft((int) $this->activityId);

        if ($activity === null) {
            return;
        }

        if ($activity->hasRequests()) {
            Session::flash('error', __('care-plan.activity_delete_has_referrals'));

            return;
        }

        try {
            Repository::carePlanActivity()->delete($activity);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to delete the draft of an activity', __('care-plan.unexpected_error'));

            return;
        }

        Session::flash('success', __('care-plan.activity_deleted'));
        $this->dispatch('care-plan-activity-updated');
    }

    /**
     * Render the confirmation modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-activity-deletion');
    }
}
