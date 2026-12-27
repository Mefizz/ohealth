<?php

declare(strict_types=1);

namespace App\Livewire\Person\Records;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

class PatientMedicationRequests extends BasePatientComponent
{
    /** 'requests' = MedicationRequestRequests (drafts/signed by us); 'prescriptions' = MedicationRequests from eHealth */
    #[Locked]
    public string $activeTab = 'requests';

    /** @var list<array<string, mixed>> */
    public array $medicationRequests = [];

    /** @var list<array<string, mixed>> */
    public array $prescriptions = [];

    /** @var list<array<string, mixed>> */
    #[Locked]
    public array $eHealthResults = [];

    public bool $isSearchMode = false;

    public string $searchRequestNumber = '';
    public ?string $searchError = null;

    public string $filterStatus = '';
    public string $filterStartedAtFrom = '';
    public string $filterStartedAtTo = '';
    public string $filterEndedAtFrom = '';
    public string $filterEndedAtTo = '';

    public ?string $expandedUuid = null;

    protected function initializeComponent(): void
    {
        $this->loadLocalData();
    }

    /**
     * Load the stored requests and prescriptions of the patient.
     *
     * @return void
     */
    #[On('medication-request-updated')]
    public function loadLocalData(): void
    {
        if ($this->personId === null) {
            $this->medicationRequests = [];
            $this->prescriptions = [];

            return;
        }

        $repo = Repository::medicationRequest();

        // Resource kind, rather than origin, determines the registry tab.
        $this->medicationRequests = $repo->searchByPersonId(
            $this->personId,
            [
                'status' => $this->filterStatus !== '' ? $this->filterStatus : null,
                'request_number' => $this->searchRequestNumber !== '' ? $this->searchRequestNumber : null,
                'started_at_from' => $this->filterStartedAtFrom !== '' ? $this->filterStartedAtFrom : null,
                'started_at_to' => $this->filterStartedAtTo !== '' ? $this->filterStartedAtTo : null,
                'ended_at_from' => $this->filterEndedAtFrom !== '' ? $this->filterEndedAtFrom : null,
                'ended_at_to' => $this->filterEndedAtTo !== '' ? $this->filterEndedAtTo : null,
                'resource_type' => MedicationRequestRequest::TYPE_REQUEST,
            ]
        );

        // Cached prescriptions from eHealth that the user previously saved to the card
        $this->prescriptions = $repo->searchEHealthPrescriptionsByPersonId(
            $this->personId,
            [
                'status' => $this->filterStatus !== '' ? $this->filterStatus : null,
                'request_number' => $this->searchRequestNumber !== '' ? $this->searchRequestNumber : null,
                'started_at_from' => $this->filterStartedAtFrom !== '' ? $this->filterStartedAtFrom : null,
                'started_at_to' => $this->filterStartedAtTo !== '' ? $this->filterStartedAtTo : null,
                'ended_at_from' => $this->filterEndedAtFrom !== '' ? $this->filterEndedAtFrom : null,
                'ended_at_to' => $this->filterEndedAtTo !== '' ? $this->filterEndedAtTo : null,
            ]
        );
    }

    public function switchTab(string $tab): void
    {
        if (!in_array($tab, ['requests', 'prescriptions'], true)) {
            return;
        }

        $this->activeTab = $tab;
        $this->resetSearch();
    }

    public function applyFilters(): void
    {
        $this->isSearchMode = false;
        $this->eHealthResults = [];
        $this->searchError = null;
        $this->loadLocalData();
    }

    public function resetFilters(): void
    {
        $this->reset([
            'searchRequestNumber',
            'filterStatus',
            'filterStartedAtFrom',
            'filterStartedAtTo',
            'filterEndedAtFrom',
            'filterEndedAtTo',
        ]);
        $this->applyFilters();
    }

    /**
     * Search eHealth for the records of the opened tab by the number and the status. The user chooses which of the found
     * ones to keep in the card.
     *
     * @return void
     */
    public function searchInEHealth(): void
    {
        $this->searchError = null;
        $this->eHealthResults = [];

        if ($this->personId === null) {
            return;
        }

        $api = $this->activeTab === 'requests' ? EHealth::medicationRequestRequest() : EHealth::medicationRequest();

        try {
            $found = $api->getBySearchParams($this->uuid, array_filter([
                'request_number' => $this->activeTab === 'requests' ? null : $this->searchRequestNumber,
                'status' => $this->activeTab === 'requests' ? strtoupper($this->filterStatus) : $this->filterStatus,
            ]))->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching for prescriptions of the patient');

            return;
        } catch (ValidationException $exception) {
            Log::channel('e_health_errors')->error('Found prescriptions are not valid', ['errors' => $exception->errors()]);
            $this->searchError = __('medication-requests.search_failed');

            return;
        }

        $this->eHealthResults = $found->toBase()
            ->map(static fn(MedicationRequestDetails $details): array => $details->all())
            ->values()
            ->all();
        $this->isSearchMode = true;
        $this->searchError = $this->eHealthResults === [] ? __('medication-requests.search_empty') : null;
    }

    /**
     * Keep the record found in eHealth in the card of the patient and show it among the stored ones.
     *
     * @param  string  $uuid
     * @return void
     */
    public function saveFromEHealth(string $uuid): void
    {
        $record = array_find($this->eHealthResults, static fn(array $found): bool => $found['id'] === $uuid);

        if ($this->personId === null || $record === null) {
            $this->searchError = __('medication-requests.search_record_missing');

            return;
        }

        try {
            Repository::medicationRequest()->syncMany(
                [objectMapper()->map(new MedicationRequestDetails($record), MedicationRequestData::class)],
                Person::findOrFail($this->personId),
                $this->activeTab === 'requests' ? MedicationRequestRequest::TYPE_REQUEST : MedicationRequestRequest::TYPE_PRESCRIPTION,
            );
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Prescription found in eHealth is not stored', __('medication-requests.import_failed'));

            return;
        }

        Session::flash('success', __('medication-requests.import_saved'));
        $this->resetSearch();
    }

    public function resetSearch(): void
    {
        $this->isSearchMode = false;
        $this->eHealthResults = [];
        $this->searchError = null;
        $this->searchRequestNumber = '';
        $this->loadLocalData();
    }

    public function toggleExpand(string $uuid): void
    {
        $this->expandedUuid = $this->expandedUuid === $uuid ? null : $uuid;
    }

    public function render(): View
    {
        return view('livewire.person.records.medication-requests');
    }
}
