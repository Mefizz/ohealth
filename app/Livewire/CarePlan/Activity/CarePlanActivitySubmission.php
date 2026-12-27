<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\BaseForm;
use App\Dto\CarePlanActivity\Ehealth as EhealthData;
use App\Enums\JobStatus;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Models\CarePlanActivity;
use App\Repositories\CarePlanActivityRepository;
use App\Repositories\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Throwable;

/**
 * Signs the stored draft of an activity and submits it to eHealth.
 */
class CarePlanActivitySubmission extends CarePlanActivityDraftComponent
{
    public BaseForm $form;

    public bool $showSignatureModal = false;

    /**
     * Check the draft, also with eHealth when it has a medical program, and open the signature modal.
     *
     * @param  int  $activityId
     * @return void
     */
    #[On('sign-care-plan-activity')]
    public function open(int $activityId): void
    {
        $this->showSignatureModal = false;

        $activity = $this->findSubmittableDraft($activityId);

        if ($activity === null || !$this->isQualified($activity)) {
            return;
        }

        $this->activityId = $activity->id;
        $this->resetValidation();
        $this->showSignatureModal = true;
    }

    /**
     * Sign the draft as it is stored and submit it. While eHealth processes it, the page of the activity is opened,
     * which follows the submission.
     *
     * @param  string  $keyContainer  Key container in base64
     * @param  string  $password
     * @return void
     * @throws ValidationException
     */
    public function sign(string $keyContainer = '', string $password = ''): void
    {
        $this->form->useSigningSecrets($keyContainer, $password);

        $signingData = $this->form->validate($this->form->signingRules());
        $activity = $this->findSubmittableDraft((int) $this->activityId);

        if ($activity === null) {
            $this->showSignatureModal = false;

            return;
        }

        try {
            $signedContent = signatureService()->signData(
                objectMapper()->map($activity, EhealthData::class)->toArray(),
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException $exception) {
            $exception->handle('Error when signing care plan activity');

            return;
        }

        $this->showSignatureModal = false;

        $status = $this->submitStatus(
            $activity,
            ['status' => CarePlanActivity::STATUS_SCHEDULED],
            static fn(): EHealthResponse => EHealth::carePlanActivity()->create(
                $activity->carePlan->person->uuid,
                $activity->carePlan->uuid,
                ['signed_data' => $signedContent, 'signed_data_encoding' => 'base64'],
            ),
        );

        if ($status === JobStatus::PENDING) {
            $this->redirectRoute('care-plans.activities.show', [legalEntity(), $this->carePlanId, $activity->id], navigate: true);
        } else {
            if ($status === JobStatus::PROCESSED) {
                $this->syncCarePlan($activity);
            }

            $this->dispatch('care-plan-activity-updated');
        }
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.activity.care-plan-activity-submission');
    }

    /**
     * Find the draft that has everything eHealth requires. The user is told why the draft can not be signed.
     *
     * @param  int  $activityId
     * @return CarePlanActivity|null
     */
    protected function findSubmittableDraft(int $activityId): ?CarePlanActivity
    {
        $activity = $this->findDraft($activityId)?->loadMissing(CarePlanActivityRepository::FHIR_RELATIONS);

        if ($activity !== null && !$activity->isComplete()) {
            Session::flash('error', __('care-plan.activity_draft_incomplete'));

            return null;
        }

        return $activity;
    }

    /**
     * Check with eHealth that the medical program covers the activity, flashing the reason when it does not.
     *
     * @param  CarePlanActivity  $activity
     * @return bool
     */
    protected function isQualified(CarePlanActivity $activity): bool
    {
        if ($activity->programIdentifier === null) {
            return true;
        }

        $payload = objectMapper()->map($activity, EhealthData::class)->toArray();

        try {
            $programs = EHealth::carePlanActivity()
                ->prequalify($activity->carePlan->person->uuid, $activity->carePlan->uuid, [
                    'activity' => Arr::except($payload, ['id', 'detail.program']),
                    'programs' => [$payload['detail']['program']],
                ])
                ->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while prequalifying a care plan activity');

            return false;
        } catch (ValidationException $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Prequalification of a care plan activity is not valid',
                __('care-plan.unexpected_error'),
            );

            return false;
        }

        $rejectedProgram = $programs->first(
            static fn(ProgramQualificationDetails $details): bool
                => $details->get('status') === ProgramQualificationStatus::INVALID->value,
        );

        if ($rejectedProgram !== null) {
            Session::flash('error', $rejectedProgram->get('rejection_reason') ?? __('care-plan.activity_prequalify_failed'));
        }

        return $rejectedProgram === null;
    }

    /**
     * Store the care plan as eHealth keeps it: the first activity makes it active.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function syncCarePlan(CarePlanActivity $activity): void
    {
        $carePlan = $activity->carePlan;

        try {
            $details = EHealth::carePlan()->getDetails($carePlan->person->uuid, $carePlan->uuid)->validate();
            Repository::carePlan()->sync($details, $carePlan->personId, $carePlan->legalEntityId);
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while refreshing the care plan of a signed activity');
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Care plan of a signed activity is not refreshed',
                __('care-plan.submission_details_pending'),
            );
        }
    }
}
