<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Enums\Person\DeviceRequestStatus;
use App\Livewire\DeviceRequest\DeviceRequestComponent;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Details of an issued device request as eHealth keeps them, with the actions on it.
 */
class PatientDeviceRequestView extends DeviceRequestComponent
{
    /**
     * eHealth ID of the device request.
     *
     * @var string
     */
    #[Locked]
    public string $deviceRequestUuid;

    /**
     * Device request as eHealth keeps it, empty when eHealth has not returned it.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $details = [];

    /**
     * Masked phone number the SMS about the device request can be sent to.
     *
     * @var string
     */
    #[Locked]
    public string $phone = '';

    /**
     * Whether eHealth has not processed the last action on the device request yet.
     *
     * @var bool
     */
    #[Locked]
    public bool $isActionPending = false;

    public bool $showDeviceCatalog = false;

    /**
     * Set the device request and get it from eHealth.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person  $person
     * @param  string  $deviceRequest
     * @return void
     */
    public function mount(LegalEntity $legalEntity, Person $person, string $deviceRequest): void
    {
        $this->personId = $person->id;
        $this->deviceRequestUuid = $deviceRequest;

        $this->load();
    }

    /**
     * Get the device request from eHealth.
     *
     * @return void
     */
    #[On('device-request-updated')]
    public function load(): void
    {
        $this->isActionPending = $this->findRecord($this->deviceRequestUuid)?->isSubmissionPending() ?? false;
        $details = $this->findDetails($this->deviceRequestUuid);

        if ($details === null) {
            return;
        }

        $this->details = $this->described($details);
        $this->phone = data_get($details, 'urgent.authentication_method_current.phone_number') ?? '';
    }

    /**
     * Get the device request again once eHealth has processed the action on it.
     *
     * @return void
     */
    public function checkAction(): void
    {
        if (!($this->findRecord($this->deviceRequestUuid)?->isSubmissionPending() ?? false)) {
            $this->load();
        }
    }

    /**
     * Status of the device request.
     *
     * @return DeviceRequestStatus|null
     */
    #[Computed]
    public function status(): ?DeviceRequestStatus
    {
        return DeviceRequestStatus::resolve($this->details['status'] ?? null);
    }

    /**
     * Whether the device request is issued by the current legal entity, which only can change it.
     *
     * @return bool
     */
    #[Computed]
    public function isOwn(): bool
    {
        return data_get($this->details, 'requester_legal_entity.identifier.value') === legalEntity()->uuid;
    }

    /**
     * Names of the device parameters keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function parameterNames(): array
    {
        return dictionary()->basics()->byName('device_request_code_parameter', false)->flattenedChildValues()->all();
    }

    /**
     * Render the page of the device request.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.person.records.device-request-view');
    }
}
