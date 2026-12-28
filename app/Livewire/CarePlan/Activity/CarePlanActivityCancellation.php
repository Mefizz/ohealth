<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\CarePlanActivity\EhealthCancel as EhealthCancelData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityCancellationForm;
use App\Models\CarePlanActivity;
use App\Repositories\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Throwable;

/**
 * Signed cancellation of an activity.
 */
class CarePlanActivityCancellation extends CarePlanActivityStatusComponent
{
    public CarePlanActivityCancellationForm $form;

    public bool $showSignatureModal = false;

    /**
     * Reasons of the cancellation, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function reasons(): array
    {
        return dictionary()->basics()
            ->byName(CarePlanActivityCancellationForm::REASON_DICTIONARY)
            ->asCodeDescription()
            ->all();
    }

    /**
     * Open the signature modal for the activity.
     *
     * @param  int  $activityId
     * @return void
     */
    #[On('cancel-care-plan-activity')]
    public function open(int $activityId): void
    {
        $activity = $this->findClosableActivity($activityId);

        if ($activity === null) {
            return;
        }

        $this->activityId = $activity->id;
        $this->form->reset('statusReason');
        $this->resetValidation();
        $this->showSignatureModal = true;
    }

    /**
     * Sign the activity as eHealth keeps it with the reason added and submit its cancellation.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     * @throws ValidationException
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $signingData = $this->form->validate();
        $activity = $this->findClosableActivity((int) $this->activityId);

        if ($activity === null) {
            $this->showSignatureModal = false;

            return;
        }

        $patientUuid = $activity->carePlan->person->uuid;
        $cancelData = objectMapper()->map($this->form, EhealthCancelData::class)->toArray();

        try {
            $response = EHealth::carePlanActivity()->getDetails($patientUuid, $activity->carePlan->uuid, $activity->uuid);
            $details = $response->validate();

            if (!$this->isChangeable($details, $activity)) {
                $this->showSignatureModal = false;
                $this->storeActualStatus($details, $activity);

                return;
            }

            $content = $response->getData();
            $signedContent = signatureService()->signData(
                [...$content, 'detail' => [...$content['detail'], ...$cancelData['detail']]],
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException|EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while signing the cancellation of a care plan activity');

            return;
        } catch (ValidationException $exception) {
            Log::channel('e_health_errors')->error('Cancelled activity is not valid', ['errors' => $exception->errors()]);
            Session::flash('error', __('care-plan.unexpected_error'));

            return;
        }

        $this->showSignatureModal = false;
        $this->submitStatus(
            $activity,
            ['status' => CarePlanActivity::STATUS_CANCELLED, 'statusReason' => $cancelData['detail']['status_reason']],
            static fn(): EHealthResponse => EHealth::carePlanActivity()->cancel(
                $patientUuid,
                $activity->carePlan->uuid,
                $activity->uuid,
                ['signed_data' => $signedContent, 'signed_data_encoding' => 'base64'],
            ),
        );
        $this->dispatch('care-plan-activity-updated');
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-activity-cancellation');
    }

    /**
     * Whether eHealth returned the activity being cancelled and has not closed it yet.
     *
     * @param  CarePlanActivityDetails  $details
     * @param  CarePlanActivity  $activity
     * @return bool
     */
    protected function isChangeable(CarePlanActivityDetails $details, CarePlanActivity $activity): bool
    {
        return $details->get('id') === $activity->uuid
            && !in_array($details->get('detail')['status'], CarePlanActivity::FINAL_STATUSES, true);
    }

    /**
     * Store the activity eHealth has already closed, so that the page shows the actual status.
     *
     * @param  CarePlanActivityDetails  $details
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function storeActualStatus(CarePlanActivityDetails $details, CarePlanActivity $activity): void
    {
        if ($details->get('id') !== $activity->uuid) {
            Session::flash('error', __('care-plan.unexpected_error'));

            return;
        }

        try {
            Repository::carePlanActivity()->sync($details, $activity->carePlan);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store a closed activity', __('care-plan.unexpected_error'));

            return;
        }

        $this->flashUnavailable();
    }
}
