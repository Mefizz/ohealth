<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Dto\DeviceRequest\EhealthCancel as EhealthCancelData;
use App\Enums\Person\DeviceRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\Signature\SignatureException;
use App\Livewire\DeviceRequest\Forms\DeviceRequestCancellationForm;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

/**
 * Signed revocation of an active device request and marking of a device request as entered in error. Both are available
 * for the device requests issued by the current legal entity.
 */
class DeviceRequestCancellation extends DeviceRequestComponent
{
    public DeviceRequestCancellationForm $form;

    public bool $showSignatureModal = false;

    /**
     * Events of the pages with the device requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'revoke-device-request' => 'openRevocation',
        'mark-in-error-device-request' => 'openMarkingInError',
    ];

    /**
     * Reasons of the selected action, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function reasons(): array
    {
        return dictionary()->basics()->byName($this->form->reasonDictionary())->asCodeDescription()->all();
    }

    /**
     * Open the signing of the device request being revoked as no longer needed.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openRevocation(string $uuid): void
    {
        $this->openSignatureModal($uuid, DeviceRequestStatus::REVOKED);
    }

    /**
     * Open the signing of the device request being marked as entered in error.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openMarkingInError(string $uuid): void
    {
        $this->openSignatureModal($uuid, DeviceRequestStatus::ENTERED_IN_ERROR);
    }

    /**
     * Sign the device request as eHealth keeps it with the new status and the reason added, and submit it.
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

        try {
            $response = EHealth::deviceRequest()->getById($this->person->uuid, $this->form->uuid);
            $details = $response->validate();

            if (!$this->isChangeable($details)) {
                $this->showSignatureModal = false;
                Session::flash('error', __('referrals.messages.action_unavailable'));

                return;
            }

            $signedContent = signatureService()->signData(
                [...$response->getData(), ...objectMapper()->map($this->form, EhealthCancelData::class)->toArray()],
                $signingData['knedp'],
                $signingData['keyContainer'],
                $signingData['password'],
                Auth::user()->party->taxId,
            );
        } catch (SignatureException|EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while signing the cancellation of a device request');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Cancelled device request is not valid');

            return;
        }

        $this->showSignatureModal = false;
        $this->submitStatus(
            $details,
            $this->form->status,
            fn(): EHealthResponse => $this->send($signedContent),
            $this->form->isRevocation() ? 'device_request:revoke' : 'device_request:mark_in_error',
        );
        $this->dispatch('device-request-updated');
    }

    /**
     * Render the signature modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request.device-request-cancellation');
    }

    /**
     * Select the device request and the status it gets, and open the signature modal.
     *
     * @param  string  $uuid
     * @param  DeviceRequestStatus  $status
     * @return void
     */
    protected function openSignatureModal(string $uuid, DeviceRequestStatus $status): void
    {
        $this->form->reset('statusReason', 'explanation');
        $this->resetValidation();

        $this->form->uuid = $uuid;
        $this->form->status = $status;
        $this->showSignatureModal = true;
    }

    /**
     * Whether eHealth returned the selected device request and it can get the selected status. An active one can be
     * revoked, one in any other status can only be marked as entered in error.
     *
     * @param  DeviceRequestDetails  $details
     * @return bool
     */
    protected function isChangeable(DeviceRequestDetails $details): bool
    {
        if (!$this->isRequested($details, $this->form->uuid)) {
            return false;
        }

        return $this->form->isRevocation()
            ? $this->isActiveOwn($details)
            : $this->isIssuedByLegalEntity($details)
                && DeviceRequestStatus::resolve($details->get('status')) !== DeviceRequestStatus::ENTERED_IN_ERROR;
    }

    /**
     * Send the signed device request to the endpoint of the selected action.
     *
     * @param  string  $signedContent
     * @return EHealthResponse
     * @throws EHealthException|EHealthConnectionException
     */
    protected function send(string $signedContent): EHealthResponse
    {
        $payload = ['signed_data' => $signedContent];

        return $this->form->isRevocation()
            ? EHealth::deviceRequest()->revoke($this->person->uuid, $this->form->uuid, $payload)
            : EHealth::deviceRequest()->markInError($this->person->uuid, $this->form->uuid, $payload);
    }
}
