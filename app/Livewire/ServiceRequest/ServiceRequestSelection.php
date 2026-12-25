<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequest;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\EHealth;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\EhealthLink;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Mappers\ServiceRequestRegistryMapper;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Throwable;

/**
 * Choice of the service request an encounter is provided by. The chosen service request is taken into work at once, so
 * that nothing but the signature is left for signing the encounter.
 */
class ServiceRequestSelection extends ServiceRequestComponent
{
    /**
     * Scope of the submissions that take a service request into work.
     */
    protected const string USE_SCOPE = 'service_request:use';

    #[Locked]
    public int $personId;

    /**
     * Number of the service request, bound to the field of the encounter form.
     */
    #[Modelable]
    public ?string $number = '';

    /**
     * Service requests of the patient to choose from.
     *
     * @var list<array<string, string|null>>
     */
    #[Locked]
    public array $options = [];

    /**
     * eHealth ID of the chosen service request taken into work.
     */
    #[Locked]
    public ?string $selectedId = null;

    /**
     * eHealth ID of the chosen service request eHealth has not taken into work yet.
     */
    #[Locked]
    public ?string $pendingId = null;

    /**
     * Set the patient whose service requests are offered.
     *
     * @param  int  $personId
     * @return void
     */
    public function mount(int $personId): void
    {
        $this->personId = $personId;
    }

    /**
     * Offer the stored service requests of the patient. Called once the field is shown.
     *
     * @return void
     */
    public function loadOptions(): void
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.search'));

            return;
        }

        $mapper = new ServiceRequestRegistryMapper();

        $this->options = ServiceRequestRequest::forPerson($this->personId)
            ->offeredForEncounter()
            ->with(['category.coding', 'priority', 'programReference', 'basedOn', 'context'])
            ->latest('id')
            ->get()
            ->map(function (ServiceRequestRequest $record) use ($mapper): array {
                $row = $mapper->map($record);

                return [
                    'id' => $record->uuid,
                    'requisition' => $row['requestNumber'],
                    'serviceName' => $row['itemName'],
                    'description' => implode(' · ', [$row['categoryLabel'], $row['priorityLabel'], $row['statusLabel']]),
                    'programName' => implode(' · ', [$row['programName'], $row['periodLabel']]),
                    'identity' => null,
                ];
            })
            ->all();
    }

    /**
     * Find the active service requests of the patient by the entered number in eHealth and choose the only one found.
     *
     * @return void
     */
    public function search(): void
    {
        if (Auth::user()->cannot('search', ServiceRequestRequest::class)
            || Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return;
        }

        $this->reset('selectedId', 'pendingId');
        $this->number = $this->formatRequisition((string) $this->number);

        $this->validate(
            ['number' => ['required', 'string', 'max:19']],
            ['number' => __('encounters.messages.referral_number_invalid')],
        );

        try {
            $this->options = $this->searchInEHealth();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching for the service request of an encounter');

            return;
        } catch (Throwable $exception) {
            $this->handleOperationErrors(
                $exception,
                'Service request of an encounter is not found',
                __('errors.ehealth.messages.electronic_referral_search_failed'),
            );

            return;
        }

        if ($this->options === []) {
            $this->addError('number', __('encounters.messages.referral_not_found'));
        } elseif (count($this->options) === 1) {
            $this->select($this->options[0]['id']);
        } else {
            Session::flash('info', __('encounters.messages.referral_number_multiple'));
        }
    }

    /**
     * Choose one of the offered service requests and take it into work.
     *
     * @param  string  $uuid
     * @return void
     */
    public function select(string $uuid): void
    {
        if (Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return;
        }

        $this->reset('selectedId', 'pendingId');
        $this->resetValidation('number');

        $option = array_find($this->options, static fn (array $option): bool => $option['id'] === $uuid);

        if ($option === null) {
            Session::flash('error', __('encounters.messages.referral_not_found'));

            return;
        }

        $this->number = $option['requisition'];

        if ($this->isUsePending($uuid)) {
            $this->pendingId = $uuid;
            Session::flash('info', __('encounters.messages.referral_use_pending'));

            return;
        }

        if (!$this->takeIntoWork($uuid, $this->patientUuid()) && $this->isUsePending($uuid)) {
            $this->pendingId = $uuid;
        }
    }

    /**
     * Show the result of taking the service request into work stored by the queued job. Polled by the page, so eHealth is
     * not asked.
     *
     * @return void
     */
    public function checkPendingUse(): void
    {
        $record = $this->pendingRecord();

        if ($record !== null) {
            $this->showUseResult($record, Repository::serviceRequest()->latestCompletion($record, self::USE_SCOPE));
        }
    }

    /**
     * Ask eHealth whether the service request is taken into work and show the result.
     *
     * @return void
     */
    public function checkUse(): void
    {
        if (Auth::user()->cannot('use', ServiceRequestRequest::class)) {
            Session::flash('error', __('service-requests.policy.use'));

            return;
        }

        $record = $this->pendingRecord();

        if ($record === null) {
            return;
        }

        $submission = Repository::serviceRequest()->latestCompletion($record, self::USE_SCOPE);

        try {
            if ($submission?->status === JobStatus::PENDING->value && $submission->href) {
                $this->finishProcessedSubmission($submission);
            }
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while checking whether a service request is taken into work');

            return;
        } catch (Throwable $exception) {
            $this->handleOperationErrors($exception, 'Use of a service request is not checked');

            return;
        }

        $this->showUseResult($record, $submission);
    }

    /**
     * Render the field with the number of the service request.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request.service-request-selection');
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
        $this->selectedId = $uuid;
        $this->dispatch('service-request-selected', uuid: $uuid);
    }

    /**
     * Get the options for the active service requests of the patient with the entered number.
     *
     * @return list<array<string, string|null>>
     * @throws EHealthException|EHealthConnectionException|Throwable
     */
    protected function searchInEHealth(): array
    {
        $patientUuid = $this->patientUuid();

        $serviceRequests = EHealth::serviceRequest()->searchForServiceRequestsByParams([
            'requisition' => $this->number,
            'status' => ServiceRequestStatus::ACTIVE->value,
            'page' => 1,
            'page_size' => 100,
        ])->validate();

        return collect($serviceRequests)
            ->filter(fn (ServiceRequestDetails $details): bool => $this->isAvailableForUse($details)
                && $details->get('requisition') === $this->number
                && data_get($details, 'subject.identifier.value') === $patientUuid)
            ->map(fn (ServiceRequestDetails $details): array => $this->toOption($details))
            ->values()
            ->all();
    }

    /**
     * Describe the service request found in eHealth for the list.
     *
     * @param  ServiceRequestDetails  $details
     * @return array<string, string|null>
     */
    protected function toOption(ServiceRequestDetails $details): array
    {
        $service = dictionary()->services()->flattened()->firstWhere('id', data_get($details, 'code.identifier.value'));
        $program = dictionary()->medicalPrograms()->firstWhere('id', data_get($details, 'program.identifier.value'));
        $age = data_get($details, 'identity.age');

        $initials = collect(['identity.first_name', 'identity.second_name'])
            ->map(static fn (string $field): string => mb_substr((string) data_get($details, $field), 0, 1))
            ->filter()
            ->map(static fn (string $letter): string => "$letter.");

        return [
            'id' => $details->get('id'),
            'requisition' => $details->get('requisition'),
            'serviceName' => $service['name'] ?? __('encounters.electronic_referral'),
            'description' => ServiceRequestStatus::labelFor($details->get('status')),
            'programName' => $program['name'] ?? __('referrals.registry.program_not_specified'),
            'identity' => collect([data_get($details, 'identity.last_name'), ...$initials])
                ->push($age === null ? null : __('encounters.referral_patient_age', ['age' => $age]))
                ->filter()
                ->implode(' '),
        ];
    }

    /**
     * Get the eHealth ID of the patient.
     *
     * @return string
     */
    protected function patientUuid(): string
    {
        return Person::findOrFail($this->personId)->uuid;
    }

    /**
     * Find the stored service request eHealth is taking into work.
     *
     * @return ServiceRequestRequest|null
     */
    protected function pendingRecord(): ?ServiceRequestRequest
    {
        return $this->pendingId === null ? null : Repository::serviceRequest()->findByUuid($this->pendingId);
    }

    /**
     * Whether eHealth has not confirmed yet that the legal entity took the service request into work.
     *
     * @param  string  $uuid
     * @return bool
     */
    protected function isUsePending(string $uuid): bool
    {
        $record = Repository::serviceRequest()->findByUuid($uuid);

        return $record !== null
            && Repository::serviceRequest()->latestCompletion($record, self::USE_SCOPE)?->status === JobStatus::PENDING->value;
    }

    /**
     * Choose the service request once it is taken into work or show why it is not.
     *
     * @param  ServiceRequestRequest  $record
     * @param  EhealthLink|null  $submission
     * @return void
     */
    protected function showUseResult(ServiceRequestRequest $record, ?EhealthLink $submission): void
    {
        if ($submission?->status === JobStatus::PENDING->value) {
            return;
        }

        $this->pendingId = null;

        if ($submission?->status === JobStatus::FAILED->value) {
            $this->showRejection($submission, 'eHealth refused to take a service request into work');

            return;
        }

        if (!$this->canManageUsage($this->toServiceRequest($record->refresh()))) {
            Session::flash('warning', __('referrals.messages.action_unavailable'));

            return;
        }

        $this->updateServiceRequest($record->uuid, []);

        Session::flash('success', __('encounters.referral_selected'));
    }
}
