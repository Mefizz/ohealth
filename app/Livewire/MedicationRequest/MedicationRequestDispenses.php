<?php

declare(strict_types=1);

namespace App\Livewire\MedicationRequest;

use App\Classes\eHealth\Api\Responses\Collections\MedicationDispenseDetails;
use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Shows when and how a prescription was dispensed in pharmacies.
 */
class MedicationRequestDispenses extends MedicationRequestComponent
{
    public bool $showDispenses = false;

    /**
     * Dispenses of the chosen prescription.
     *
     * @var list<array{uuid: string, date: string, status: string}>
     */
    #[Locked]
    public array $dispenses = [];

    /**
     * Get the dispenses of the prescription and show them.
     *
     * @param  string  $uuid
     * @return void
     */
    #[On('show-medication-request-dispenses')]
    public function open(string $uuid): void
    {
        $this->reset('showDispenses', 'dispenses');
        $record = $this->findIssued($uuid);

        if ($record === null) {
            return;
        }

        try {
            $dispenses = EHealth::medicationDispense()
                ->getByMedicationRequest($record->person->uuid, $record->prescriptionUuid())
                ->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting the dispenses of a prescription');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Dispenses of a prescription are not valid');

            return;
        }

        if ($dispenses->isEmpty()) {
            Session::flash('info', __('medication-requests.not_dispensed'));

            return;
        }

        $this->dispenses = $dispenses->toBase()->map(static fn(MedicationDispenseDetails $dispense): array => [
            'uuid' => $dispense->get('id'),
            'date' => CarbonImmutable::parse($dispense->get('dispensed_at'))->format(config('app.date_format')),
            'status' => __('medication-requests.dispense_statuses.' . $dispense->get('status')),
        ])->values()->all();
        $this->showDispenses = true;
    }

    /**
     * Render the dispenses.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.medication-request.medication-request-dispenses');
    }
}
