<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Classes\eHealth\EHealthResponse;
use App\Enums\JobStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\CarePlanActivity;
use App\Traits\LogsExceptions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Change of the status of a signed activity, submitted to eHealth from the pages of the care plan and of the activity.
 */
abstract class CarePlanActivityStatusComponent extends Component
{
    use LogsExceptions;

    /**
     * Local ID of the care plan.
     *
     * @var int
     */
    #[Locked]
    public int $carePlanId;

    /**
     * Local ID of the activity being closed.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $activityId = null;

    /**
     * Find the activity of the care plan the user can close. The user is told why the activity can not be closed.
     *
     * @param  int  $activityId
     * @return CarePlanActivity|null
     */
    protected function findClosableActivity(int $activityId): ?CarePlanActivity
    {
        $activity = CarePlanActivity::closableBy(Auth::user(), legalEntity())
            ->whereCarePlanId($this->carePlanId)
            ->find($activityId);

        if ($activity === null) {
            $this->flashUnavailable();

            return null;
        }

        if ($activity->hasOpenRequests()) {
            Session::flash('error', __('care-plan.activity_has_open_requests.' . $activity->resolvedKind()));

            return null;
        }

        return $activity;
    }

    /**
     * Submit the new status of the activity. eHealth either changes it at once or processes the change with a job,
     * which is followed until it is finished.
     *
     * @param  CarePlanActivity  $activity
     * @param  array{status: string, statusReason?: array, outcomeCodeableConcept?: list<array>}  $changes
     * @param  callable(): EHealthResponse  $send
     * @return JobStatus Pending while eHealth processes the change
     */
    protected function submitStatus(CarePlanActivity $activity, array $changes, callable $send): JobStatus
    {
        try {
            $result = RemoteEHealthLinksProcessing::submitOperation($activity, $changes, $send);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while changing the status of a care plan activity');

            return JobStatus::FAILED;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

            return JobStatus::FAILED;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Submitted change of an activity is not stored', __('care-plan.unexpected_error'));

            return JobStatus::FAILED;
        }

        if ($result === null) {
            Session::flash('info', __('care-plan.submission_pending'));

            return JobStatus::PENDING;
        }

        Session::flash('success', match ($changes['status']) {
            CarePlanActivity::STATUS_SCHEDULED => __('care-plan.activity_signed'),
            CarePlanActivity::STATUS_CANCELLED => __('care-plan.activity_cancelled'),
            CarePlanActivity::STATUS_COMPLETED => __('care-plan.activity_completed'),
        });

        return JobStatus::PROCESSED;
    }

    /**
     * Tell the user that the status of the activity can no longer be changed and refresh the page.
     *
     * @return void
     */
    protected function flashUnavailable(): void
    {
        Session::flash('error', __('care-plan.activity_status_change_unavailable'));
        $this->dispatch('care-plan-activity-updated');
    }
}
