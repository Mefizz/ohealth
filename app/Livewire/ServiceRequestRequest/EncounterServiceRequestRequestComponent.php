<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Classes\eHealth\EHealth;
use App\Enums\MedicalProgram\Type as MedicalProgramType;
use App\Enums\ResourceType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\ClinicalRequest\ClinicalRequestComponent;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm as Form;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\MedicalEventsRequestStatuses;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\Dictionary\ServiceSearch;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

/**
 * Form of a service request issued in a finished encounter, either separately or under a care plan. Shared by the pages
 * creating the draft and editing it.
 */
abstract class EncounterServiceRequestRequestComponent extends ClinicalRequestComponent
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
        return $this->form->performerSpecialityOptions();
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
     * Form of the draft.
     *
     * @return Form
     */
    protected function draftForm(): Form
    {
        return $this->form;
    }

    /**
     * Request the service of the chosen activity.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function fillFromActivity(CarePlanActivity $activity): void
    {
        $this->form->fillFromActivity($activity, $this->remainingQuantity);
        $this->selectedService = $this->requestedService();
    }

    /**
     * Quantity of the activity taken by its other service requests, drafts included.
     *
     * @param  CarePlanActivity  $activity
     * @return float
     */
    protected function issuedQuantity(CarePlanActivity $activity): float
    {
        return MedicalEventsRepository::serviceRequest()->sumIssuedQuantityByActivity(
            $activity->uuid,
            array_values(array_diff(MedicalEventsRequestStatuses::EXCLUDED_FROM_ISSUED_SUM, ['draft', 'new'])),
            $this->form->uuid === '' ? null : $this->form->uuid,
        );
    }

    /**
     * Issue the service request in the chosen encounter, which also decides whether the patient is transferred.
     *
     * @return void
     */
    public function updatedSelectedEncounterId(): void
    {
        $this->reset('performerName', 'divisions');
        $this->form->reset('performer', 'locationReference', 'performerType');

        parent::updatedSelectedEncounterId();

        if ($this->form->performer !== '') {
            $this->form->category = Form::TRANSFER_OF_CARE;
        } elseif ($this->form->isTransferOfCare()) {
            $this->form->category = '';
        }
    }

    /**
     * Fill the form from the encounter along with the legal entity the patient is transferred to.
     *
     * @return void
     */
    protected function loadEncounter(): void
    {
        parent::loadEncounter();

        $destinationUuid = $this->resolveEncounterModelForStandalone()?->transferDestinationUuid();

        if ($destinationUuid !== null) {
            $this->form->performer = $destinationUuid;
            $this->performerName = Repository::legalEntity()->displayNameByUuid($destinationUuid);
            $this->loadDivisions();
        }
    }

    /**
     * Requested service from the catalog; a service that is no longer there is shown by its UUID.
     *
     * @return array{id: string, code: string, name: string, type: string}
     */
    protected function requestedService(): array
    {
        return dictionary()->services()->flattened()->firstWhere('id', $this->form->serviceId) ?? [
            'id' => $this->form->serviceId,
            'code' => $this->form->serviceId,
            'name' => __('encounters.service'),
            'type' => $this->form->serviceType,
        ];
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
     * @param  CarePlanActivity|null  $activity  Activity the service request is based on
     * @param  CarePlan|null  $carePlan  Care plan a new activity is added to along with the service request
     * @return array
     */
    protected function rulesForStoring(?CarePlanActivity $activity = null, ?CarePlan $carePlan = null): array
    {
        $rules = $this->form->rulesForStoring(array_column($this->divisions, 'uuid'), array_keys($this->specialities));

        if ($carePlan !== null) {
            return [...$rules, ...$this->form->rulesForNewActivity($carePlan)];
        }

        if ($activity === null) {
            return $rules;
        }

        $rules = [...$rules, ...$this->form->rulesForActivity($activity)];

        if ($this->remainingQuantity !== null) {
            $rules['quantity'][] = 'max:' . $this->remainingQuantity;
        }

        return $rules;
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
        $carePlan = $this->isInCarePlan && $this->activityId === self::NEW_ACTIVITY ? $this->findCarePlanForActivity() : null;
        $activity = $this->isInCarePlan && $carePlan === null ? $this->findActivity() : null;

        if ($this->isInCarePlan && $carePlan === null && $activity === null) {
            Session::flash('error', __('referrals.activity_required'));

            return null;
        }

        $this->remainingQuantity = $activity === null ? null : $this->remainingQuantity($activity);
        $this->form->fillPermittedResources();

        if ($this->validateForm($this->rulesForStoring($activity, $carePlan)) === null) {
            return null;
        }

        try {
            $serviceRequest = $this->storeWithActivity($carePlan, $this->storeServiceRequest(...));
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store service request draft');

            return null;
        }

        if ($serviceRequest === null) {
            Session::flash('error', __('referrals.draft_not_editable'));
        }

        return $serviceRequest;
    }

    public function render(): View
    {
        return view('livewire.encounter-package.encounter-referral-create');
    }
}
