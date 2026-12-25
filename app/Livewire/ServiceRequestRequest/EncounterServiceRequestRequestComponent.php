<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Classes\eHealth\EHealth;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Enums\ResourceType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\EncounterPackage\EncounterDocumentCreate;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm as Form;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\Repository;
use App\Services\Dictionary\ServiceSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Form of a service request issued in a finished encounter, shared by the pages creating the draft and editing it.
 */
abstract class EncounterServiceRequestRequestComponent extends EncounterDocumentCreate
{
    /**
     * Types of the divisions a patient can be transferred to.
     */
    protected const array TRANSFER_DIVISION_TYPES = ['CLINIC', 'LICENSED_UNIT', 'AMBULANT_CLINIC', 'FAP'];

    /**
     * Number of services shown for a search query.
     */
    protected const int FOUND_SERVICES_LIMIT = 15;

    public Form $form;

    /**
     * Local ID of the employee who issues the service request, null when there is no such employee.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $requesterId = null;

    /**
     * Local ID of the division the service request is issued in.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $divisionId = null;

    /**
     * Name of the legal entity the patient is transferred to.
     *
     * @var string
     */
    #[Locked]
    public string $performerName = '';

    /**
     * Divisions of the legal entity the patient is transferred to.
     *
     * @var list<array{uuid: string, name: string, type: string}>
     */
    #[Locked]
    public array $divisions = [];

    /**
     * Authentication methods the patient can be informed with.
     *
     * @var list<array{uuid: string, label: string}>
     */
    #[Locked]
    public array $authMethods = [];

    /**
     * Code or name the service is searched by.
     *
     * @var string
     */
    public string $serviceQuery = '';

    /**
     * Whether the found services answer the current query.
     *
     * @var bool
     */
    public bool $isServiceSearched = false;

    /**
     * Services found by the query.
     *
     * @var list<array{id: string, code: string, name: string, category: string|null}>
     */
    public array $foundServices = [];

    /**
     * Requested service shown on the page.
     *
     * @var array{id: string, code: string, name: string, type: string}|null
     */
    public ?array $selectedService = null;

    /**
     * Store the service request mapped from the form as a draft, null when the draft can no longer be changed.
     *
     * @return ServiceRequestRequest|null
     * @throws Throwable
     */
    abstract protected function storeServiceRequest(): ?ServiceRequestRequest;

    /**
     * Validate the form and keep the service request as a local draft.
     *
     * @return void
     */
    abstract public function save(): void;

    /**
     * Store the draft and get it ready to be signed.
     *
     * @return void
     */
    abstract public function prepareSignature(): void;

    /**
     * Active medical programs that pay for services.
     *
     * @return list<array{id: string, name: string, medical_program_settings: array|null}>
     */
    #[Computed]
    public function programs(): array
    {
        return dictionary()->medicalPrograms()
            ->where('is_active', true)
            ->where('type', MedicalProgramType::SERVICE->value)
            ->map(static fn(array $program): array => [
                'id' => $program['id'],
                'name' => $program['name'],
                'medical_program_settings' => $program['medical_program_settings'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Specialities of the employee the patient is transferred to, or the specialities allowed for hospitalization;
     * none for the other categories.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function specialities(): array
    {
        return match (true) {
            $this->form->performer !== '' => dictionary()->basics()->byName('SPECIALITY_TYPE')->asCodeDescription()->all(),
            $this->form->isHospitalization() => $this->form->hospitalizationSpecialityOptions(),
            default => [],
        };
    }

    /**
     * Find the services that can be requested by a part of their code or name.
     *
     * @return void
     */
    public function searchServices(): void
    {
        $query = trim($this->serviceQuery);

        $this->isServiceSearched = $query !== '';
        $this->foundServices = array_slice(
            ServiceSearch::filterByQueryNeedle(
                ServiceSearch::flattenRequestable(dictionary()->services()->all()),
                $query,
            ),
            0,
            self::FOUND_SERVICES_LIMIT,
        );
    }

    /**
     * Request the service found by the query.
     * Its category is taken from the catalog, except for a transfer, while for a group of services the user chooses it.
     *
     * @param  string  $serviceId
     * @return void
     */
    public function selectService(string $serviceId): void
    {
        $service = dictionary()->services()->flattened()->firstWhere('id', $serviceId);

        if ($service === null) {
            Session::flash('error', __('referrals.service_unavailable'));

            return;
        }

        $isGroup = $service['type'] === ResourceType::SERVICE_GROUP->value;

        if ($isGroup && !$service['request_allowed']) {
            Session::flash('error', __('care-plan.service_group_referral_not_allowed'));

            return;
        }

        $this->form->serviceId = $service['id'];
        $this->form->serviceType = $service['type'];

        if ($this->form->performer === '') {
            $this->form->category = $isGroup ? '' : (ServiceSearch::requestCategory($service) ?? $this->form->category);
        }

        $this->selectedService = $service;
        $this->reset('serviceQuery', 'isServiceSearched', 'foundServices');
        $this->resetValidation(['form.serviceId', 'form.category']);
    }

    /**
     * Request the service picked in the catalog and close it.
     *
     * @param  array{id: string}  $service
     * @return void
     */
    #[On('encounter-referral-service-selected')]
    public function selectServiceFromCatalog(array $service): void
    {
        $this->selectService((string) ($service['id'] ?? ''));

        $this->dispatch('encounter-referral-service-catalog-close');
    }

    /**
     * Ability of the encounter policy the page requires.
     *
     * @return string
     */
    protected function documentAbility(): string
    {
        return 'createServiceRequest';
    }

    /**
     * Fill the fields taken from the patient and the encounter, which the user does not change.
     *
     * @return void
     */
    protected function initializeComponent(): void
    {
        $encounter = $this->resolveEncounterModelForStandalone();

        $this->form->patientUuid = $this->uuid;
        $this->form->encounterUuid = $encounter->uuid;
        $this->form->episodeUuid = (string) $encounter->episode?->value;

        $this->loadRequester($encounter);
        $this->loadAuthMethods();

        $destinationUuid = $encounter->transferDestinationUuid();

        if ($destinationUuid !== null) {
            $this->form->performer = $destinationUuid;
            $this->performerName = Repository::legalEntity()->displayNameByUuid($destinationUuid);
            $this->loadDivisions();
        }
    }

    /**
     * Set the performer of the encounter as the requester, or the employee of the user when the encounter has none.
     *
     * @param  Encounter  $encounter
     * @return void
     */
    protected function loadRequester(Encounter $encounter): void
    {
        $requester = Employee::whereNotNull('uuid')->whereUuid($encounter->performer?->value)->first()
            ?? Auth::user()->activeDoctorEmployee();

        $this->requesterId = $requester?->id;
        $this->divisionId = $requester?->division_id
            ?? Division::whereNotNull('uuid')->whereUuid($encounter->division?->value)->value('id');

        $this->form->requesterEmployeeUuid = (string) $requester?->uuid;
        $this->form->requesterLegalEntityUuid = (string) $requester?->legalEntity?->uuid;
    }

    /**
     * Get the authentication methods of the patient. The service request can be issued without informing the patient,
     * so it stays available when eHealth does not return them.
     *
     * @return void
     */
    protected function loadAuthMethods(): void
    {
        try {
            $authMethods = EHealth::person()->getAuthMethods($this->uuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting authentication methods of the patient');

            return;
        } catch (ValidationException $exception) {
            $this->handleOperationErrors($exception, 'Authentication methods of the patient are not valid');

            return;
        }

        foreach ($authMethods as $authMethod) {
            if (isset($authMethod['uuid'])) {
                $this->authMethods[] = [
                    'uuid' => $authMethod['uuid'],
                    'label' => implode(' · ', array_filter([$authMethod['type'], $authMethod['phone_number'] ?? null])),
                ];
            }
        }
    }

    /**
     * Get the divisions of the legal entity the patient is transferred to.
     *
     * @return void
     */
    protected function loadDivisions(): void
    {
        try {
            $divisions = EHealth::division()->search($this->form->performer)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while searching divisions for a transfer', __('encounters.referral_divisions_unavailable'));

            return;
        } catch (ValidationException $exception) {
            $this->handleOperationErrors(
                $exception,
                'Divisions for a transfer are not valid',
                __('encounters.referral_divisions_invalid_response'),
            );

            return;
        }

        $this->divisions = $divisions->whereIn('type', self::TRANSFER_DIVISION_TYPES)->values()->all();

        if ($this->divisions === []) {
            Session::flash('warning', __('encounters.referral_no_eligible_divisions'));
        }
    }

    /**
     * Rules the form has to meet to be stored, either as a draft or before it is signed.
     *
     * @return array
     */
    protected function rulesForStoring(): array
    {
        return $this->form->rulesForStoring(
            array_column($this->divisions, 'uuid'),
            array_keys($this->specialities),
        );
    }

    /**
     * Validate the form against the given rules, flashing the first error; returns `null` when the data is invalid.
     *
     * @param  array  $rules
     * @return array|null
     */
    protected function validateForm(array $rules): ?array
    {
        try {
            return $this->form->validateWithPeriod($rules);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }
    }

    /**
     * Fill the resources the performer gets access to, validate the form and store the draft,
     * flashing the reason when it is not stored.
     *
     * @return ServiceRequestRequest|null
     */
    protected function storeDraft(): ?ServiceRequestRequest
    {
        $this->form->fillPermittedResources();

        if ($this->validateForm($this->rulesForStoring()) === null) {
            return null;
        }

        try {
            $serviceRequest = $this->storeServiceRequest();
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store service request draft');

            return null;
        }

        if ($serviceRequest === null) {
            Session::flash('error', __('referrals.draft_not_editable'));
        }

        return $serviceRequest;
    }

    /**
     * Log an error of an eHealth operation other than a refusal of eHealth and show it to the user.
     *
     * @param  Throwable  $exception
     * @param  string  $logMessage
     * @param  string|null  $flashMessage  Message shown instead of the default one
     * @return void
     */
    protected function handleOperationErrors(Throwable $exception, string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, [
            'class' => static::class,
            'exception' => $exception::class,
            'error_message' => $exception->getMessage(),
        ]);

        Session::flash('error', $flashMessage ?? __('referrals.messages.operation_failed'));
    }

    public function render(): View
    {
        return view('livewire.encounter-package.encounter-referral-create');
    }
}
