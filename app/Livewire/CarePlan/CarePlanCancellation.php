<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\CarePlan\EhealthCancel as EhealthCancelData;
use App\Enums\CarePlanStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\CarePlan\Forms\CarePlanCancellationForm;
use App\Models\CarePlan;
use App\Repositories\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Throwable;

/**
 * Signed cancellation of a care plan by its author.
 */
class CarePlanCancellation extends CarePlanStatusComponent
{
    public CarePlanCancellationForm $form;

    public bool $showSignatureModal = false;

    /**
     * Reasons of the cancellation, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function reasons(): array
    {
        return dictionary()->basics()->byName(CarePlanCancellationForm::REASON_DICTIONARY)->asCodeDescription()->all();
    }

    /**
     * Open the signature modal.
     *
     * @return void
     */
    #[On('cancel-care-plan')]
    public function open(): void
    {
        $this->form->reset('statusReason');
        $this->resetValidation();
        $this->showSignatureModal = true;
    }

    /**
     * Sign the care plan as eHealth keeps it with the reason added and submit its cancellation.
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
        $carePlan = CarePlan::cancellableBy(Auth::user(), legalEntity())->find($this->carePlanId);

        if ($carePlan === null) {
            $this->showSignatureModal = false;
            $this->flashUnavailable();

            return;
        }

        $cancelData = objectMapper()->map($this->form, EhealthCancelData::class)->toArray();

        try {
            $response = EHealth::carePlan()->getDetails($carePlan->person->uuid, $carePlan->uuid);
            $details = $response->validate();

            if (!$this->isChangeable($details, $carePlan)) {
                $this->showSignatureModal = false;
                $this->storeActualStatus($details, $carePlan);

                return;
            }

            $signedContent = signatureService()->signData(
                [...Arr::except($response->getData(), 'activities'), ...$cancelData],
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException|EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while signing the cancellation of a care plan');

            return;
        } catch (ValidationException $exception) {
            Log::channel('e_health_errors')->error('Cancelled care plan is not valid', ['errors' => $exception->errors()]);
            Session::flash('error', __('care-plan.unexpected_error'));

            return;
        }

        $this->showSignatureModal = false;
        $this->submitStatus(
            $carePlan,
            CarePlanStatus::CANCELLED,
            $cancelData['status_reason'],
            static fn(): EHealthResponse => EHealth::carePlan()->cancel(
                $carePlan->person->uuid,
                $carePlan->uuid,
                ['signed_data' => $signedContent, 'signed_data_encoding' => 'base64'],
            ),
        );
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.care-plan.care-plan-cancellation');
    }

    /**
     * Whether eHealth returned the care plan being cancelled and has not closed it yet.
     *
     * @param  CarePlanDetails  $details
     * @param  CarePlan  $carePlan
     * @return bool
     */
    protected function isChangeable(CarePlanDetails $details, CarePlan $carePlan): bool
    {
        return $details->get('id') === $carePlan->uuid && !CarePlanStatus::fromStored($details->get('status'))->isTerminal();
    }

    /**
     * Store the care plan eHealth has already closed, so that its page shows the actual status.
     *
     * @param  CarePlanDetails  $details
     * @param  CarePlan  $carePlan
     * @return void
     */
    protected function storeActualStatus(CarePlanDetails $details, CarePlan $carePlan): void
    {
        if ($details->get('id') !== $carePlan->uuid) {
            Session::flash('error', __('care-plan.unexpected_error'));

            return;
        }

        try {
            Repository::carePlan()->sync($details, $carePlan->personId, $carePlan->legalEntityId);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store a closed care plan', __('care-plan.unexpected_error'));

            return;
        }

        $this->flashUnavailable();
    }
}
