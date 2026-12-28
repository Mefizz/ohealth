<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Repositories\MedicalEvents\Repository;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;

/**
 * Completion of the stored service requests of a patient. The page with the list opens it by an event and reloads the
 * list once a service request is changed.
 */
class ServiceRequestCompletion extends ServiceRequestCompletionComponent
{
    #[Locked]
    public int $personId;

    /**
     * Events of the page with the list of service requests.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'complete-service-request' => 'openCompleteModal',
        'check-service-request-completion' => 'checkReferralCompletion',
    ];

    /**
     * Set the patient and the completions to follow.
     *
     * @param  int  $personId
     * @param  array<string, bool>  $pendingCompletions  Keyed by the eHealth ID of the service request
     * @return void
     */
    public function mount(int $personId, array $pendingCompletions = []): void
    {
        $this->personId = $personId;
        $this->pendingCompletions = $pendingCompletions;
    }

    /**
     * Render the completion modal.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request.service-request-completion');
    }

    /**
     * {@inheritDoc}
     */
    protected function findServiceRequest(string $uuid): ?array
    {
        $record = Repository::serviceRequest()->findByUuid($uuid);

        return $record?->personId === $this->personId ? $this->toServiceRequest($record) : null;
    }

    /**
     * {@inheritDoc}
     */
    protected function updateServiceRequest(string $uuid, array $changes): void
    {
        $this->dispatch('service-request-updated');
    }
}
