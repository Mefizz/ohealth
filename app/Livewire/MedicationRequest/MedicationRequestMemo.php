<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Informs the patient about a prescription issued by the current legal entity: prints the memo of eHealth and sends the
 * SMS again. The page with the prescriptions calls it by an event.
 */
class MedicationRequestMemo extends Component
{
    #[Locked]
    public int $personId;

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
     * Set the patient whose prescriptions are shown on the page.
     *
     * @param  int  $personId
     * @return void
     */
    public function mount(int $personId): void
    {
        $this->personId = $personId;
    }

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
        } catch (ValidationException) {
            Session::flash('error', __('medication-requests.printout_unavailable'));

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

        try {
            EHealth::medicationRequest()->resendSms($record->prescriptionUuid())->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while resending the SMS about a prescription');

            return;
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());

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

    /**
     * Prescription of the patient, or the signed request it is created from, flashing the reason when there is none.
     *
     * @param  string  $uuid
     * @return MedicationRequestRequest|null
     */
    protected function findIssued(string $uuid): ?MedicationRequestRequest
    {
        $record = MedicationRequestRequest::forPerson($this->personId)
            ->issuedByLegalEntity(legalEntity())
            ->whereUuid($uuid)
            ->with('person')
            ->first();

        if ($record?->prescriptionUuid() === null) {
            Session::flash('error', __('medication-requests.not_issued'));

            return null;
        }

        return $record;
    }
}
