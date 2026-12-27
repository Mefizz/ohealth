<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Stores the prescriptions of a patient and the requests to issue them as eHealth keeps them now.
 * The pages with the prescriptions reload them once it is done.
 */
class MedicationRequestSynchronization extends MedicationRequestComponent
{
    /**
     * UUID of the care plan the prescriptions are limited to, null for all the prescriptions of the patient.
     *
     * @var string|null
     */
    #[Locked]
    public ?string $carePlanUuid = null;

    /**
     * Get the latest prescriptions and requests from eHealth and store them.
     *
     * @return void
     */
    #[On('synchronize-medication-requests')]
    public function synchronize(): void
    {
        $person = Person::findOrFail($this->personId);
        $filters = array_filter(['care_plan_id' => $this->carePlanUuid]);

        try {
            $prescriptions = EHealth::medicationRequest()->getBySearchParams($person->uuid, $filters)->validate();
            $requests = EHealth::medicationRequestRequest()->getBySearchParams($person->uuid, $filters)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while synchronizing prescriptions');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Synchronized prescriptions are not valid');

            return;
        }

        try {
            Repository::medicationRequest()->syncMany(
                $prescriptions->toBase()->map($this->mapped(...))->all(),
                $person,
                MedicationRequestRequest::TYPE_PRESCRIPTION,
            );
            Repository::medicationRequest()->syncMany(
                $requests->toBase()->map($this->mapped(...))->all(),
                $person,
                MedicationRequestRequest::TYPE_REQUEST,
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Synchronized prescriptions are not stored', __('medication-requests.import_failed'));

            return;
        }

        Session::flash('success', __('medication-requests.synchronized', ['count' => $prescriptions->count() + $requests->count()]));
        $this->dispatch('medication-request-updated');
    }

    /**
     * Render the messages of the synchronization.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request.medication-request-synchronization');
    }

    /**
     * Validated response mapped to model attributes.
     *
     * @param  MedicationRequestDetails  $details
     * @return MedicationRequestData
     */
    protected function mapped(MedicationRequestDetails $details): MedicationRequestData
    {
        return objectMapper()->map($details, MedicationRequestData::class);
    }
}
