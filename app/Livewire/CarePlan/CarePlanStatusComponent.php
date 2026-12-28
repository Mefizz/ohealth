<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\EHealthResponse;
use App\Enums\CarePlanStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\CarePlan;
use App\Traits\LogsExceptions;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Change of the status of a signed care plan, submitted to eHealth from the page of the care plan.
 */
abstract class CarePlanStatusComponent extends Component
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
     * Submit the new status of the care plan. eHealth either changes it at once, then the page the care plan was created
     * from is opened, or processes the change with a job, which is followed until it is finished.
     *
     * @param  CarePlan  $carePlan
     * @param  CarePlanStatus  $status
     * @param  array  $statusReason  Codeable concept with the reason
     * @param  callable(): EHealthResponse  $send
     * @return void
     */
    protected function submitStatus(CarePlan $carePlan, CarePlanStatus $status, array $statusReason, callable $send): void
    {
        try {
            $result = RemoteEHealthLinksProcessing::submitOperation(
                $carePlan,
                ['status' => $status->value, 'statusReason' => $statusReason],
                $send,
            );
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while changing the status of a care plan');
            $this->dispatch('care-plan-submission-status-updated');

            return;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->dispatch('care-plan-submission-status-updated');

            return;
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Submitted change of a care plan is not stored', __('care-plan.unexpected_error'));

            return;
        }

        if ($result === null) {
            Session::flash('info', __('care-plan.submission_pending'));
            $this->dispatch('care-plan-submission-status-updated');
        } else {
            Session::flash(
                'success',
                __($status === CarePlanStatus::CANCELLED ? 'care-plan.care_plan_cancelled' : 'care-plan.care_plan_completed'),
            );
            $this->redirectFromClosedCarePlan($carePlan);
        }
    }

    /**
     * Open the encounter the care plan is based on, or the care plans of the patient when it is not stored.
     *
     * @param  CarePlan  $carePlan
     * @return void
     */
    protected function redirectFromClosedCarePlan(CarePlan $carePlan): void
    {
        if ($carePlan->encounterId === null) {
            $this->redirectRoute('persons.care-plans', [legalEntity(), $carePlan->personId], navigate: true);
        } else {
            $this->redirectRoute(
                'persons.encounters.package.show',
                [legalEntity(), $carePlan->personId, $carePlan->encounterId],
                navigate: true,
            );
        }
    }

    /**
     * Tell the user that the status of the care plan can no longer be changed and refresh its page.
     *
     * @return void
     */
    protected function flashUnavailable(): void
    {
        Session::flash('error', __('care-plan.status_change_unavailable'));
        $this->dispatch('care-plan-submission-status-updated');
    }
}
