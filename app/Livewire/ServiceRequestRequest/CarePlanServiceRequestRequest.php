<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest;

use App\Classes\eHealth\EHealth;
use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Dto\ServiceRequest\Model as ServiceRequestData;
use App\Enums\ResourceType;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\MedicalEventsRequestStatuses;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\Dictionary\ServiceSearch;
use App\Traits\LogsExceptions;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Drawer issuing a service request for a care plan activity: keeps the draft of the service request
 * and hands it over to the signing.
 */
class CarePlanServiceRequestRequest extends Component
{
    use LogsExceptions;

    public ServiceRequestDraftForm $form;

    /**
     * Local ID of the care plan the activities belong to.
     *
     * @var int
     */
    #[Locked]
    public int $carePlanId;

    /**
     * Local ID of the activity the service request is issued for.
     *
     * @var int|null
     */
    #[Locked]
    public ?int $activityId = null;

    /**
     * Local ID of the employee who issues the service request.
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
     * Quantity of the activity left for new service requests, null when the activity sets no quantity.
     *
     * @var float|null
     */
    #[Locked]
    public ?float $remainingQuantity = null;

    #[Locked]
    public string $carePlanTitle = '';

    #[Locked]
    public string $activityName = '';

    #[Locked]
    public string $serviceName = '';

    #[Locked]
    public string $programName = '';

    /**
     * Categories the user chooses from for a group of services.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $categories = [];

    /**
     * Authentication methods the patient can be informed with.
     *
     * @var list<array{uuid: string, label: string}>
     */
    #[Locked]
    public array $authMethods = [];

    /**
     * Grounds of the activity shown in the drawer.
     *
     * @var list<array{type: string, name: string}>
     */
    #[Locked]
    public array $reasons = [];

    public bool $showDrawer = false;

    /**
     * Events of the care plan pages.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        'issue-care-plan-service-request' => 'open',
    ];

    /**
     * Set the care plan whose activities get service requests.
     *
     * @param  int  $carePlanId
     * @return void
     */
    public function mount(int $carePlanId): void
    {
        $this->carePlanId = $carePlanId;
    }

    /**
     * Fill the form from the unsigned draft of the activity, or from the activity when it has none, and open the drawer.
     *
     * @param  int  $activityId
     * @return void
     */
    public function open(int $activityId): void
    {
        $this->showDrawer = false;
        $this->resetValidation();
        $activity = $this->findActivity($activityId);

        if ($activity === null) {
            Session::flash('error', __('care-plan.document_context_unavailable'));

            return;
        }

        if ($activity->resolvedKind() !== 'service_request') {
            Session::flash('error', __('care-plan.referral_wrong_activity_kind'));

            return;
        }

        if (!$activity->isOpenForRequests()) {
            Session::flash('error', __('care-plan.referral_activity_unavailable'));

            return;
        }

        $carePlan = $activity->carePlan;
        $draft = MedicalEventsRepository::serviceRequest()->findDraftByActivity($activity->uuid);

        $this->form->reset();
        $this->activityId = $activity->id;

        if ($draft !== null && $draft->personId === $carePlan->personId) {
            $this->form->fill(objectMapper()->map($draft, DraftFormData::class));
            Session::flash('info', __('care-plan.referral_unsigned_draft_found', [
                'document' => __('care-plan.document_type_service_referral'),
            ]));
        } else {
            $this->fillFromActivity($carePlan, $activity);
        }

        if (!$this->isRequestable()) {
            Session::flash('error', __('care-plan.service_group_referral_not_allowed'));

            return;
        }

        $this->fillContext($carePlan, $activity);
        $this->loadLabels($carePlan, $activity);
        $this->loadAuthMethods($carePlan->person->uuid);

        if (!in_array($this->form->informWith, array_column($this->authMethods, 'uuid'), true)) {
            $this->form->informWith = $this->authMethods[0]['uuid'] ?? '';
        }

        $this->showDrawer = true;
    }

    /**
     * Validate the form and keep the service request as a local draft.
     *
     * @return void
     */
    public function save(): void
    {
        if ($this->storeDraft() !== null) {
            Session::flash('success', __('referrals.draft_saved'));
            $this->dispatch('service-request-updated');
        }
    }

    /**
     * Store the draft and hand it over to the signing.
     *
     * @return void
     */
    public function prepareSignature(): void
    {
        if ($this->storeDraft() === null) {
            return;
        }

        $this->showDrawer = false;
        $this->dispatch('service-request-updated');
        $this->dispatch('sign-service-request-request', uuid: $this->form->uuid);
    }

    /**
     * Render the drawer.
     *
     * @return View
     */
    public function render(): View
    {
        return view('livewire.service-request-request.care-plan-service-request-request');
    }

    /**
     * Activity of the care plan of the current legal entity, null when there is no such activity.
     *
     * @param  int  $activityId
     * @return CarePlanActivity|null
     */
    protected function findActivity(int $activityId): ?CarePlanActivity
    {
        return CarePlanActivity::whereKey($activityId)
            ->whereHas('carePlan', fn(Builder $carePlan) => $carePlan
                ->whereKey($this->carePlanId)
                ->whereLegalEntityId(legalEntity()->id))
            ->with([
                'carePlan.person',
                'carePlan.encounter.performer',
                'carePlan.encounter.division',
                'productReferenceIdentifier',
                'reasonReferences.type.coding',
            ])
            ->first();
    }

    /**
     * Fill a new draft from the activity: its service, program, quantity, grounds and scheduled period.
     * The period starts no earlier than in half an hour, so that the service request can be signed in time.
     *
     * @param  CarePlan  $carePlan
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function fillFromActivity(CarePlan $carePlan, CarePlanActivity $activity): void
    {
        $context = MedicalEventsRepository::serviceRequest()->activityContext($activity->uuid, $carePlan->personId);
        $service = dictionary()->services()->flattened()->firstWhere('id', $activity->productReference);

        $this->form->uuid = Str::uuid()->toString();
        $this->form->serviceId = (string) $activity->productReference;
        $this->form->serviceType = $context['service_type'] ?? ResourceType::SERVICE->value;
        $this->form->category = $this->form->serviceType === ResourceType::SERVICE_GROUP->value
            ? ''
            : (ServiceSearch::requestCategory($service ?? []) ?? 'procedure');
        $this->form->quantity = min($this->remainingQuantity($activity) ?? 1.0, 1.0);
        $this->form->quantitySystem = $context['quantity_system'] ?? 'SERVICE_UNIT';
        $this->form->quantityCode = $context['quantity_code'] ?? 'PIECE';
        $this->form->programId = (string) ($context['program_id'] ?? '');
        $this->form->reasonReference = $activity->reasonReferences
            ->map(static fn(Identifier $identifier): array => [
                'uuid' => $identifier->value,
                'type' => DraftFormData::resourceType($identifier) ?: ResourceType::CONDITION->value,
            ])
            ->values()
            ->all();

        $scheduledPeriod = data_get(Repository::carePlanActivity()->getResource($activity), 'detail.scheduledPeriod', []);
        $earliestStart = CarbonImmutable::now()->addMinutes(30)->startOfMinute();
        $start = isset($scheduledPeriod['start'])
            ? CarbonImmutable::parse($scheduledPeriod['start'])->setTimezone(config('app.timezone'))
            : null;
        $start = $start !== null && $start->greaterThan($earliestStart) ? $start : $earliestStart;
        $end = isset($scheduledPeriod['end'])
            ? CarbonImmutable::parse($scheduledPeriod['end'])->setTimezone(config('app.timezone'))
            : $start->addMonths(3);

        $this->form->startedAt = $start->format(config('app.date_format'));
        $this->form->startTime = $start->format('H:i');
        $this->form->endedAt = $end->format(config('app.date_format'));
        $this->form->endTime = $end->format('H:i');
    }

    /**
     * Whether the requested service can be referred to: a group of services has to be allowed for service requests.
     *
     * @return bool
     */
    protected function isRequestable(): bool
    {
        if ($this->form->serviceType !== ResourceType::SERVICE_GROUP->value) {
            return true;
        }

        $group = dictionary()->services()->flattened()->firstWhere('id', $this->form->serviceId);

        return ($group['request_allowed'] ?? false) === true;
    }

    /**
     * Fill the fields the user does not change: the patient, the encounter, the care plan with its activity
     * and the requester. The requester is the performer of the encounter, then the author of the activity,
     * then the doctor the user works as.
     *
     * @param  CarePlan  $carePlan
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function fillContext(CarePlan $carePlan, CarePlanActivity $activity): void
    {
        $encounter = $carePlan->encounter;
        $requester = Employee::whereNotNull('uuid')->whereUuid($encounter?->performer?->value)->first()
            ?? ($activity->author_id !== null ? Employee::find($activity->author_id) : null)
            ?? Auth::user()->activeDoctorEmployee();

        $this->requesterId = $requester?->id;
        $this->divisionId = $requester?->division_id
            ?? Division::whereNotNull('uuid')->whereUuid($encounter?->division?->value)->value('id');

        $this->form->patientUuid = (string) $carePlan->person->uuid;
        $this->form->encounterUuid = (string) $encounter?->uuid;
        $this->form->episodeUuid = (string) $encounter?->episode?->value;
        $this->form->requesterEmployeeUuid = (string) $requester?->uuid;
        $this->form->requesterLegalEntityUuid = (string) $requester?->legalEntity?->uuid;
        $this->form->basedOn = [
            ['uuid' => (string) $carePlan->uuid, 'type' => ResourceType::CARE_PLAN->value],
            ['uuid' => (string) $activity->uuid, 'type' => ResourceType::ACTIVITY->value],
        ];
    }

    /**
     * Load the names shown in the drawer, the remaining quantity and the categories of a group of services.
     *
     * @param  CarePlan  $carePlan
     * @param  CarePlanActivity  $activity
     * @return void
     */
    protected function loadLabels(CarePlan $carePlan, CarePlanActivity $activity): void
    {
        $service = dictionary()->services()->flattened()->firstWhere('id', $this->form->serviceId);
        $program = dictionary()->medicalPrograms()->firstWhere('id', $this->form->programId);

        $this->carePlanTitle = (string) $carePlan->title;
        $this->activityName = (string) $activity->description;
        $this->serviceName = $activity->productReferenceIdentifier?->displayValue
            ?? ($service === null ? __('care-plan.service_name_unavailable') : trim($service['code'] . ' ' . $service['name']));
        $this->programName = $program['name'] ?? $this->form->programId;
        $this->remainingQuantity = $this->remainingQuantity($activity);
        $this->reasons = $activity->reasonReferences
            ->map(static fn(Identifier $identifier): array => [
                'type' => DraftFormData::resourceType($identifier),
                'name' => $identifier->displayValue ?? __('care-plan.ground_name_unavailable'),
            ])
            ->values()
            ->all();
        $this->categories = $this->form->serviceType === ResourceType::SERVICE_GROUP->value
            ? dictionary()->basics()
                ->byName('eHealth/SNOMED/service_request_categories')
                ->asCodeDescription()
                ->except(ServiceRequestDraftForm::TRANSFER_OF_CARE)
                ->all()
            : [];
    }

    /**
     * Get the authentication methods of the patient. The service request can be issued without informing the patient,
     * so the drawer opens when eHealth does not return them.
     *
     * @param  string  $patientUuid
     * @return void
     */
    protected function loadAuthMethods(string $patientUuid): void
    {
        $this->authMethods = [];

        try {
            $authMethods = EHealth::person()->getAuthMethods($patientUuid)->validate();
        } catch (EHealthException|EHealthConnectionException $exception) {
            $exception->handle('Error while getting authentication methods of the patient');

            return;
        } catch (ValidationException $exception) {
            $this->handleDatabaseErrors(
                $exception,
                'Authentication methods of the patient are not valid',
                __('referrals.messages.operation_failed'),
            );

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
     * Quantity of the activity not taken by its other service requests, drafts included;
     * null when the activity sets no quantity.
     *
     * @param  CarePlanActivity  $activity
     * @return float|null
     */
    protected function remainingQuantity(CarePlanActivity $activity): ?float
    {
        if ($activity->quantity === null) {
            return null;
        }

        $issued = MedicalEventsRepository::serviceRequest()->sumIssuedQuantityByActivity(
            $activity->uuid,
            array_values(array_diff(MedicalEventsRequestStatuses::EXCLUDED_FROM_ISSUED_SUM, ['draft', 'new'])),
            $this->form->uuid === '' ? null : $this->form->uuid,
        );

        return max(0.0, $activity->quantity - $issued);
    }

    /**
     * Fill the resources the performer gets access to, validate the form against the remaining quantity
     * of the activity and store the draft, flashing the reason when it is not stored.
     *
     * @return ServiceRequestRequest|null
     */
    protected function storeDraft(): ?ServiceRequestRequest
    {
        $activity = $this->activityId === null ? null : $this->findActivity($this->activityId);

        if ($activity === null) {
            Session::flash('error', __('care-plan.document_context_unavailable'));

            return null;
        }

        $this->remainingQuantity = $this->remainingQuantity($activity);
        $this->form->fillPermittedResources();
        $rules = $this->form->rulesForStoring();

        if ($this->remainingQuantity !== null) {
            $rules['quantity'][] = 'max:' . $this->remainingQuantity;
        }

        try {
            $this->form->validateWithPeriod($rules);
        } catch (ValidationException $exception) {
            Session::flash('error', $exception->validator->errors()->first());
            $this->setErrorBag($exception->validator->getMessageBag());

            return null;
        }

        try {
            $serviceRequest = $this->storeServiceRequest($activity->carePlan->personId);
        } catch (Throwable $exception) {
            $this->handleDatabaseErrors($exception, 'Failed to store service request draft of a care plan');

            return null;
        }

        if ($serviceRequest === null) {
            Session::flash('error', __('referrals.draft_not_editable'));
        }

        return $serviceRequest;
    }

    /**
     * Store the service request mapped from the form as a new draft, or as the changes of its draft;
     * null when the draft has been submitted or is no longer a draft.
     *
     * @param  int  $personId
     * @return ServiceRequestRequest|null
     */
    protected function storeServiceRequest(int $personId): ?ServiceRequestRequest
    {
        $data = objectMapper()->map($this->form, ServiceRequestData::class);
        $draftId = ServiceRequestRequest::forPerson($personId)->whereUuid($this->form->uuid)->value('id');
        $requester = ['employee_id' => $this->requesterId, 'division_id' => $this->divisionId];

        if ($draftId === null) {
            return MedicalEventsRepository::serviceRequest()->save(
                $data,
                new ServiceRequestRequest(['person_id' => $personId, ...$requester]),
            );
        }

        return MedicalEventsRepository::serviceRequest()->withLockedRequest(
            $personId,
            $draftId,
            static fn(ServiceRequestRequest $serviceRequest): ?ServiceRequestRequest => $serviceRequest->isEditableRequest()
                ? MedicalEventsRepository::serviceRequest()->save($data, $serviceRequest->fill($requester))
                : null,
        );
    }
}
