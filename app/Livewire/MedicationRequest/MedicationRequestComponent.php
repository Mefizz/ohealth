<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Traits\LogsExceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Action on the issued prescriptions of a patient. The pages with the prescriptions call it by an event.
 */
abstract class MedicationRequestComponent extends Component
{
    use LogsExceptions;

    /**
     * Local ID of the patient.
     *
     * @var int
     */
    #[Locked]
    public int $personId;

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
     * Prescription of the patient, or the signed request it is created from, flashing the reason when there is none.
     *
     * @param  string  $uuid
     * @return MedicationRequestRequest|null
     */
    protected function findIssued(string $uuid): ?MedicationRequestRequest
    {
        $record = MedicationRequestRequest::forPerson($this->personId)->whereUuid($uuid)->with('person')->first();

        if ($record?->prescriptionUuid() === null) {
            Session::flash('error', __('medication-requests.not_issued'));

            return null;
        }

        return $record;
    }

    /**
     * Log the errors of a response that does not match the contract of eHealth and tell the user about it.
     *
     * @param  ValidationException  $exception
     * @param  string  $logMessage
     * @param  string|null  $flashMessage  Message shown instead of the default one
     * @return void
     */
    protected function handleInvalidResponse(ValidationException $exception, string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, ['errors' => $exception->errors()]);
        Session::flash('error', $flashMessage ?? __('referrals.messages.operation_failed'));
    }
}
