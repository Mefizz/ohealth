<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Person\DeviceRequestStatus;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\On;

/**
 * Completion of an active device request issued without a quantity once the patient does not need it any more.
 */
class DeviceRequestCompletion extends DeviceRequestComponent
{
    /**
     * Check the device request with eHealth and complete it.
     *
     * @param  string  $uuid
     * @return void
     */
    #[On('complete-device-request')]
    public function complete(string $uuid): void
    {
        $details = $this->findDetails($uuid);

        if ($details === null) {
            return;
        }

        if (!$this->isActiveOwn($details)) {
            Session::flash('error', __('device-requests.validation.active_request_required'));

            return;
        }

        if ($details->get('quantity') !== null) {
            Session::flash('error', __('device-requests.validation.complete_without_quantity'));

            return;
        }

        $this->submitStatus(
            $details,
            DeviceRequestStatus::COMPLETED,
            fn(): EHealthResponse => EHealth::deviceRequest()->complete($this->person->uuid, $uuid),
            'device_request:complete',
        );
        $this->dispatch('device-request-updated');
    }

    /**
     * Render the messages of the action.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request.device-request-completion');
    }
}
