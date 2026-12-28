<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\DeviceRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Livewire\DeviceRequest\Forms\DeviceRequestSmsForm;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Picqer\Barcode\BarcodeGeneratorPNG;
use Throwable;

/**
 * Informs the patient about an issued device request: prints the memo and sends the SMS again.
 */
class DeviceRequestMemo extends DeviceRequestComponent
{
    /**
     * Width of the narrowest bar of the barcode in pixels.
     */
    protected const int BARCODE_BAR_WIDTH = 2;

    /**
     * Height of the barcode in pixels.
     */
    protected const int BARCODE_HEIGHT = 50;

    public DeviceRequestSmsForm $form;

    public bool $showSmsModal = false;

    /**
     * Events of the pages with the device requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'print-device-request' => 'printMemo',
        'resend-device-request-sms' => 'openSms',
    ];

    /**
     * Pass the memo about the device request to the browser for printing. The patient without an authentication phone
     * gets the redemption code only from the memo, so the memo is not printed without it.
     *
     * @param  string  $uuid
     * @return void
     */
    public function printMemo(string $uuid): void
    {
        $details = $this->findDetails($uuid);

        if ($details === null) {
            return;
        }

        if ($this->isCodeMissing($details)) {
            Session::flash('error', __('device-requests.validation.print_code_unavailable'));

            return;
        }

        try {
            $memo = view('livewire.device-request.printout', [
                'record' => $this->described($details),
                'person' => $this->person,
                'barcode' => $this->barcode($details->get('requisition')),
                'verificationCode' => data_get($details, 'urgent.verification_code'),
                'program' => $this->program(data_get($details, 'program.identifier.value')),
            ])->render();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Error while preparing the memo about a device request',
                __('referrals.messages.memo_failed'),
            );

            return;
        }

        $this->dispatch('device-request-memo-prepared', html: $memo);
    }

    /**
     * Warn that the SMS can be sent again only once and ask to confirm the phone number it goes to.
     *
     * @param  string  $uuid
     * @return void
     */
    public function openSms(string $uuid): void
    {
        $this->showSmsModal = false;
        $details = $this->findDetails($uuid);

        if ($details === null || !$this->isSmsAvailable($details)) {
            return;
        }

        $this->form->uuid = $uuid;
        $this->form->phone = $this->phone($details);
        $this->form->isPhoneConfirmed = false;
        $this->resetValidation();
        $this->showSmsModal = true;
    }

    /**
     * Send the SMS again. The attempt is stored before it, so the patient does not get the SMS twice.
     *
     * @return void
     * @throws ValidationException
     */
    public function resendSms(): void
    {
        $this->form->validate();

        $details = $this->findDetails($this->form->uuid);

        if ($details === null || !$this->isSmsAvailable($details)) {
            $this->showSmsModal = false;

            return;
        }

        if ($this->phone($details) !== $this->form->phone) {
            $this->form->phone = $this->phone($details);
            $this->form->isPhoneConfirmed = false;
            $this->addError('form.isPhoneConfirmed', __('device-requests.validation.sms_phone_required'));

            return;
        }

        $this->showSmsModal = false;

        if (!Repository::deviceRequest()->storeSmsAttempt($this->form->uuid, $this->person->uuid)) {
            Session::flash('error', __('device-requests.validation.sms_already_attempted'));

            return;
        }

        $this->sendSms($this->form->uuid);
    }

    /**
     * Render the confirmation of the SMS and the listener that prints the memo.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request.device-request-memo');
    }

    /**
     * Send the SMS and follow the job eHealth processes it with. The attempt is deleted only when eHealth has definitely
     * rejected it.
     *
     * @param  string  $uuid
     * @return void
     */
    protected function sendSms(string $uuid): void
    {
        try {
            $job = EHealth::deviceRequest()->resendSms($this->person->uuid, $uuid)->validate();
        } catch (EHealthException $exception) {
            if ($exception->getCode() < Response::HTTP_INTERNAL_SERVER_ERROR && $exception->getCode() !== Response::HTTP_REQUEST_TIMEOUT) {
                Repository::deviceRequest()->deleteSmsAttempt($uuid);
            }

            $exception->handle('Error while resending the SMS about a device request');

            return;
        } catch (EHealthConnectionException $exception) {
            $exception->handle('Error while resending the SMS about a device request');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Response to resending the SMS about a device request is not valid');

            return;
        }

        $record = $this->findRecord($uuid);

        if ($record !== null) {
            try {
                RemoteEHealthLinksProcessing::track(RemoteEHealthLinksProcessing::startSubmission($record, [
                    'resource' => ['id' => $uuid, 'status' => $record->status],
                    'changes' => ['status' => $record->status],
                    'requiredScope' => RemoteEHealthLinksProcessing::SCOPE_DEVICE_REQUEST_SMS,
                    'legalEntityId' => legalEntity()->id,
                ]), $job);
            } catch (Throwable $exception) {
                $this->handleDatabaseErrors($exception, 'Resent SMS about a device request is not followed');
            }
        }

        Session::flash('success', __('device-requests.messages.sms_accepted'));
    }

    /**
     * Whether the SMS about the device request can be sent, flashing the reason when it can not.
     *
     * @param  DeviceRequestDetails  $details
     * @return bool
     */
    protected function isSmsAvailable(DeviceRequestDetails $details): bool
    {
        $error = match (true) {
            DeviceRequestStatus::resolve($details->get('status')) !== DeviceRequestStatus::ACTIVE => 'active_request_required',
            $this->phone($details) === '' => 'sms_phone_missing',
            default => null,
        };

        if ($error !== null) {
            Session::flash('error', __("device-requests.validation.$error"));
        }

        return $error === null;
    }

    /**
     * Masked phone number of the current authentication method of the patient, empty when there is none.
     *
     * @param  DeviceRequestDetails  $details
     * @return string
     */
    protected function phone(DeviceRequestDetails $details): string
    {
        return data_get($details, 'urgent.authentication_method_current.phone_number') ?? '';
    }

    /**
     * Whether the patient has to get the redemption code from the memo and eHealth has not returned it.
     *
     * @param  DeviceRequestDetails  $details
     * @return bool
     */
    protected function isCodeMissing(DeviceRequestDetails $details): bool
    {
        return $details->get('program') !== null
            && blank(data_get($details, 'urgent.verification_code'))
            && !in_array(
                data_get($details, 'urgent.authentication_method_current.type'),
                [AuthenticationMethod::OTP->value, AuthenticationMethod::THIRD_PERSON->value],
                true,
            );
    }

    /**
     * Medical program of the device request with its source of funding, empty when it is issued without a program.
     *
     * @param  string|null  $programId
     * @return array<string, mixed>
     */
    protected function program(?string $programId): array
    {
        return $programId === null ? [] : (dictionary()->medicalPrograms()->firstWhere('id', $programId) ?? []);
    }

    /**
     * CODE128A barcode of the device request number as a base64 PNG image.
     *
     * @param  string  $requisition
     * @return string
     */
    protected function barcode(string $requisition): string
    {
        $generator = new BarcodeGeneratorPNG();

        return base64_encode($generator->getBarcode(
            $requisition,
            $generator::TYPE_CODE_128_A,
            self::BARCODE_BAR_WIDTH,
            self::BARCODE_HEIGHT,
        ));
    }
}
