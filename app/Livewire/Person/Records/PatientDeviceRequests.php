<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Enums\MedicalProgram\Type;
use App\Enums\Person\DeviceRequestStatus;
use App\Livewire\DeviceRequest\DeviceRequestIndex;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;

/**
 * Device requests in the card of the patient: the ones found in eHealth and the drafts of the user.
 */
class PatientDeviceRequests extends DeviceRequestIndex
{
    /**
     * Drafts of the user that meet the filters, in the structure of the device requests eHealth returns.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function drafts(): array
    {
        if (!in_array($this->filters->parameters['status'], ['', DeviceRequestStatus::DRAFT->value], true)) {
            return [];
        }

        return DeviceRequestRequest::forPerson($this->personId)
            ->draftedBy(Auth::user(), legalEntity())
            ->latest()
            ->get()
            ->map(static fn(DeviceRequestRequest $draft): array => [
                ...$draft->requestPayload,
                'id' => $draft->uuid,
                'status' => DeviceRequestStatus::DRAFT->value,
                'authored_on' => $draft->createdAt->toIso8601String(),
            ])
            ->filter($this->filters->matches(...))
            ->values()
            ->all();
    }

    /**
     * Types of medical devices, descriptions keyed by codes.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function deviceTypes(): array
    {
        $basics = dictionary()->basics();

        return $basics->byName('eHealth/assistive_devices')->flattenedChildValues()->all()
            + $basics->byName('device_definition_classification_type')->flattenedChildValues()->all();
    }

    /**
     * Active medical programs of medical devices.
     *
     * @return list<array<string, mixed>>
     */
    #[Computed]
    public function programs(): array
    {
        return dictionary()->medicalPrograms()
            ->where('is_active', true)
            ->where('type', Type::DEVICE->value)
            ->values()
            ->all();
    }

    /**
     * Render the device requests of the patient.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.person.records.device-requests', [
            'person' => $this->person,
            'records' => [...$this->drafts, ...$this->requests],
        ]);
    }

    /**
     * {@inheritDoc}
     */
    protected function loadPage(): void
    {
        unset($this->drafts);

        if ($this->filters->parameters['status'] === DeviceRequestStatus::DRAFT->value) {
            $this->filters->toQuery(localDraft: true);
            $this->requests = [];
            $this->totalPages = 1;

            return;
        }

        parent::loadPage();
    }

    /**
     * {@inheritDoc}
     */
    protected function selectRequesterEntity(): void
    {
        $this->filters->validateOnly('parameters.requester_legal_entity');
        $this->filters->requesterEntitySearch = $this->filters->parameters['requester_legal_entity'];
    }
}
