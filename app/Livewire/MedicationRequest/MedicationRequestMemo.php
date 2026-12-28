<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

/**
 * Informs the patient about an issued prescription: prints the memo of eHealth and sends the SMS again.
 */
class MedicationRequestMemo extends MedicationRequestComponent
{
    /**
     * Events of the pages with the prescriptions.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'print-medication-request' => 'printMemo',
        'resend-medication-request-sms' => 'resendSms',
    ];

    /**
     * Pass the memo about the prescription to the browser for printing.
     *
     * @param  string  $uuid
     * @return void
     */
    public function printMemo(string $uuid): void
    {
        $record = $this->findIssued($uuid);

        if ($record === null) {
            return;
        }

        try {
            $memo = EHealth::medicationRequest()->getPrintoutForm($record->person->uuid, $record->prescriptionUuid())->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting the memo about a prescription', __('medication-requests.printout_unavailable'));

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Memo about a prescription is not valid', __('medication-requests.printout_unavailable'));

            return;
        }

        $this->dispatch('medication-request-memo-prepared', html: $memo['printout_form']);
    }

    /**
     * Send the patient the SMS with the number and the code of the prescription again.
     *
     * @param  string  $uuid
     * @return void
     */
    public function resendSms(string $uuid): void
    {
        $record = $this->findIssued($uuid);

        if ($record === null) {
            return;
        }

        if ($record->isNotificationDisabled()) {
            Session::flash('error', __('medication-requests.notification_disabled'));

            return;
        }

        try {
            EHealth::medicationRequest()->resendSms($record->prescriptionUuid())->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while resending the SMS about a prescription');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Prescription returned after resending the SMS is not valid');

            return;
        }

        Session::flash('success', __('medication-requests.sms_resent'));
    }

    /**
     * Render the messages of the actions.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request.medication-request-memo');
    }
}
