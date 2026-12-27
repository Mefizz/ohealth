<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\DeviceRequest\Forms\DeviceRequestSearchForm;
use App\Models\Declaration;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Search of the device requests of a patient in eHealth. The registry of the legal entity asks to choose the patient first.
 */
class DeviceRequestIndex extends Component
{
    /**
     * Local ID of the patient, null until the patient is chosen.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $personId = null;

    /**
     * Whether the page belongs to the card of the patient, so the patient can't be changed.
     *
     * @var bool
     */
    #[Locked]
    public bool $isPatientFixed = false;

    public string $patientSearch = '';

    #[Locked]
    public array $patients = [];

    public DeviceRequestSearchForm $filters;

    /**
     * Name or UUID of the legal entity that issued the device requests.
     *
     * @var string
     */
    public string $requesterEntitySearch = '';

    /**
     * Device requests on the current page as eHealth keeps them.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $requests = [];

    #[Locked]
    public int $page = 1;

    #[Locked]
    public int $totalPages = 1;

    /**
     * Set the patient when the page belongs to the card of the patient and find the device requests of the patient.
     *
     * @param  LegalEntity  $legalEntity
     * @param  Person|null  $person
     * @return void
     */
    public function mount(LegalEntity $legalEntity, ?Person $person = null): void
    {
        if ($person?->exists) {
            $this->personId = $person->id;
            $this->isPatientFixed = true;
            $this->search();
        }
    }

    /**
     * Patient the device requests are issued for.
     *
     * @return Person|null
     */
    #[Computed]
    public function person(): ?Person
    {
        return $this->personId === null ? null : Person::findOrFail($this->personId);
    }

    /**
     * Drafts of device requests of the patient the user has saved.
     *
     * @return list<array{uuid: string, device: string, updatedAt: string}>
     */
    #[Computed]
    public function drafts(): array
    {
        if ($this->personId === null) {
            return [];
        }

        return DeviceRequestRequest::forPerson($this->personId)
            ->draftedBy(Auth::user(), legalEntity())
            ->latest()
            ->get()
            ->map(static fn(DeviceRequestRequest $draft): array => [
                'uuid' => $draft->uuid,
                'device' => data_get($draft->requestPayload, 'data.device_name') ?: $draft->deviceId,
                'updatedAt' => $draft->updatedAt->format('d.m.Y H:i'),
            ])
            ->all();
    }

    /**
     * Known legal entities the device requests can be filtered by.
     *
     * @return list<array{uuid: string, name: string}>
     */
    #[Computed]
    public function legalEntityOptions(): array
    {
        return Repository::legalEntity()->getLegalEntitiesList();
    }

    /**
     * Find patients by the surname.
     *
     * @return void
     * @throws ValidationException
     */
    public function searchPatients(): void
    {
        if ($this->isPatientFixed) {
            return;
        }

        $this->validate(['patientSearch' => ['required', 'string', 'min:3', 'max:100']]);
        $this->patients = Repository::person()->searchBySurname(trim($this->patientSearch));
    }

    /**
     * Choose the patient and find the device requests of the patient.
     *
     * @param  int  $id
     * @return void
     */
    public function openPatient(int $id): void
    {
        if ($this->isPatientFixed) {
            return;
        }

        $this->personId = Person::whereNotNull('uuid')->findOrFail($id)->id;
        $this->patients = [];
        unset($this->person, $this->drafts);
        $this->resetFilters();
    }

    /**
     * Return to the choice of the patient.
     *
     * @return void
     */
    public function clearPatient(): void
    {
        if ($this->isPatientFixed) {
            return;
        }

        $this->reset('personId', 'requests', 'page', 'totalPages', 'patients', 'requesterEntitySearch');
        $this->filters->reset();
        $this->resetValidation();
        unset($this->person, $this->drafts);
    }

    /**
     * Clear the filters and find all the device requests of the patient.
     *
     * @return void
     */
    public function resetFilters(): void
    {
        $this->filters->reset();
        $this->reset('requesterEntitySearch');
        $this->search();
    }

    /**
     * Find the device requests by the filters from the first page.
     *
     * @return void
     * @throws ValidationException
     */
    public function search(): void
    {
        $this->page = 1;
        $this->resetValidation();
        $this->loadPage();
    }

    /**
     * Open the page of the found device requests.
     *
     * @param  int  $page
     * @return void
     * @throws ValidationException
     */
    public function goToPage(int $page): void
    {
        $this->page = max(1, min($this->totalPages, $page));
        $this->loadPage();
    }

    /**
     * Render the registry.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.device-request.device-request-index', ['legalEntity' => legalEntity(), 'person' => $this->person]);
    }

    /**
     * Get the current page of the device requests from eHealth.
     *
     * @return void
     * @throws ValidationException
     */
    protected function loadPage(): void
    {
        abort_if($this->personId === null, 404);

        $this->requests = [];
        $this->selectRequesterEntity();
        $filters = $this->filters->toQuery();

        if (!$this->isRequesterAvailable()) {
            return;
        }

        try {
            $response = EHealth::deviceRequest()->getBySearchParams($this->person->uuid, [
                ...$filters,
                ...array_filter(['requester_legal_entity' => $this->filters->parameters['requester_legal_entity']]),
                'page' => $this->page,
            ]);
            $this->requests = $response->validate()
                ->toBase()
                ->map(static fn(DeviceRequestDetails $details): array => $details->all())
                ->values()
                ->all();
            $this->totalPages = $response->getPaging()['total_pages'] ?? 1;
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching for device requests');
        } catch (ValidationException $exception) {
            Log::channel('e_health_errors')->error('Found device requests are not valid', ['errors' => $exception->errors()]);
            Session::flash('error', __('device-requests.messages.invalid_response'));
        }
    }

    /**
     * Set the filter by the legal entity from its name or UUID entered by the user.
     *
     * @return void
     * @throws ValidationException
     */
    protected function selectRequesterEntity(): void
    {
        $this->validate(['requesterEntitySearch' => ['nullable', 'string', 'max:500']]);
        $search = trim($this->requesterEntitySearch);

        if ($search === '' || Str::isUuid($search)) {
            $this->filters->parameters['requester_legal_entity'] = $search;

            return;
        }

        $matches = array_filter(
            $this->legalEntityOptions,
            static fn(array $entity): bool => mb_strtolower($entity['name']) === mb_strtolower($search),
        );

        if (count($matches) !== 1) {
            throw ValidationException::withMessages([
                'requesterEntitySearch' => __('device-requests.labels.choose_entity_from_list'),
            ]);
        }

        $this->filters->parameters['requester_legal_entity'] = array_first($matches)['uuid'];
    }

    /**
     * Limit the search to the current legal entity when the user has no access to the medical data of the patient.
     *
     * @return bool False when another legal entity is selected without the access
     */
    protected function isRequesterAvailable(): bool
    {
        $selected = $this->filters->parameters['requester_legal_entity'];

        if ($selected === legalEntity()->uuid || $this->hasPatientAccess()) {
            return true;
        }

        if ($selected !== '') {
            $message = __('device-requests.policy.patient_access_required');
            $this->addError('requesterEntitySearch', $message);
            $this->addError('filters.parameters.requester_legal_entity', $message);
            Session::flash('error', $message);

            return false;
        }

        $this->filters->parameters['requester_legal_entity'] = legalEntity()->uuid;
        $this->requesterEntitySearch = legalEntity()->uuid;

        return true;
    }

    /**
     * Whether a declaration or an approval opens the medical data of the patient to the user.
     *
     * @return bool
     */
    protected function hasPatientAccess(): bool
    {
        return Declaration::accessGrantedTo(Auth::user(), $this->person, legalEntity())->exists()
            || Approval::accessGrantedTo(Auth::user(), $this->person, legalEntity())->exists();
    }
}
