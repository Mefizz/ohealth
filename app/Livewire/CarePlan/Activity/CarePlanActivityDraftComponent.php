<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Models\CarePlanActivity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * Action on the unsigned draft of an activity.
 */
abstract class CarePlanActivityDraftComponent extends CarePlanActivityStatusComponent
{
    /**
     * Find the draft of the care plan the user can change. The user is told when there is no such draft.
     *
     * @param  int  $activityId
     * @return CarePlanActivity|null
     */
    protected function findDraft(int $activityId): ?CarePlanActivity
    {
        $activity = CarePlanActivity::draftFor(Auth::user(), legalEntity())
            ->whereCarePlanId($this->carePlanId)
            ->find($activityId);

        if ($activity === null) {
            Session::flash('error', __('care-plan.activity_draft_unavailable'));
            $this->dispatch('care-plan-activity-updated');
        }

        return $activity;
    }
}
