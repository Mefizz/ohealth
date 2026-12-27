<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest;

use App\Classes\eHealth\EHealth;
use App\Enums\DeviceDispense\Status;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Shows when and where the devices of a device request were dispensed.
 */
class DeviceRequestDispenses extends DeviceRequestComponent
{
    /**
     * Largest page of dispenses eHealth returns.
     */
    protected const int PAGE_SIZE = 100;

    public bool $showDispenses = false;

    /**
     * eHealth ID of the device request the dispenses belong to.
     *
     * @var string
     */
    #[Locked]
    public string $deviceRequestUuid = '';

    /**
     * Dispenses of the device request.
     *
     * @var list<array{uuid: string, date: string|null, status: string}>
     */
    #[Locked]
    public array $dispenses = [];

    /**
     * Opened dispense as eHealth keeps it, with the status as a label.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $details = [];

    /**
     * Get the dispenses of the device request and show them.
     *
     * @param  string  $uuid
     * @return void
     */
    #[On('show-device-request-dispenses')]
    public function open(string $uuid): void
    {
        $this->reset('showDispenses', 'dispenses', 'details');

        try {
            $dispenses = EHealth::deviceDispense()->getBySearchParams($this->person->uuid, [
                'based_on' => $uuid,
                'page_size' => self::PAGE_SIZE,
            ])->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting the dispenses of a device request');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Dispenses of a device request are not valid');

            return;
        }

        if ($dispenses === []) {
            Session::flash('info', __('device-requests.labels.dispenses_empty'));

            return;
        }

        $this->deviceRequestUuid = $uuid;
        $this->dispenses = array_map(static fn(array $dispense): array => [
            'uuid' => $dispense['uuid'],
            'date' => $dispense['when_handed_over'] ?? null,
            'status' => Status::from($dispense['status'])->label(),
        ], $dispenses);
        $this->showDispenses = true;
    }

    /**
     * Get the details of a dispense of the opened device request.
     *
     * @param  string  $uuid
     * @return void
     */
    public function showDetails(string $uuid): void
    {
        $this->reset('details');

        try {
            $details = EHealth::deviceDispense()->getById($this->person->uuid, $uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting a dispense of a device request');

            return;
        } catch (ValidationException $exception) {
            $this->handleInvalidResponse($exception, 'Dispense of a device request is not valid');

            return;
        }

        if (data_get($details, 'based_on.identifier.value') !== $this->deviceRequestUuid) {
            Session::flash('error', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->details = [...$details, 'status' => Status::from($details['status'])->label()];
    }

    /**
     * Render the dispenses.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request.device-request-dispenses');
    }
}
