<?php

declare(strict_types=1);

namespace App\Livewire\ServiceRequestRequest\Forms;

use App\Dto\ServiceRequest\DraftForm as DraftFormData;
use App\Enums\CarePlanActivityKind;
use App\Enums\ResourceType;
use App\Livewire\ClinicalRequest\Forms\ClinicalRequestDraftForm;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\Dictionary\ServiceSearch;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Draft of a service request, which is stored, checked with the medical program and signed.
 */
class ServiceRequestDraftForm extends ClinicalRequestDraftForm
{
    /**
     * Category of the service requests that transfer the patient to another legal entity.
     */
    public const string TRANSFER_OF_CARE = 'transfer_of_care';

    /**
     * Category of the service requests that refer the patient to hospitalization in another legal entity.
     */
    public const string HOSPITALIZATION = 'hospitalization';

    /**
     * Category of the service requests for laboratory procedures, which give the performer no access to other records.
     */
    public const string LABORATORY_PROCEDURE = 'laboratory_procedure';

    #[Locked]
    public string $intent = 'order';

    public string $serviceId = '';

    /**
     * Resource type of the requested service: a service or a group of services.
     *
     * @var string
     */
    #[Locked]
    public string $serviceType = ResourceType::SERVICE->value;

    public string $category = '';

    public string $priority = 'routine';

    #[Locked]
    public string $quantitySystem = 'SERVICE_UNIT';

    public string $quantityCode = 'PIECE';

    public string $note = '';

    public string $patientInstruction = '';

    /** @var list<array{uuid: string, type: string}> */
    public array $reasonReference = [];

    /** @var list<array{uuid: string, type: string}> */
    public array $supportingInfo = [];

    /**
     * Episodes of care and diagnostic reports the performer gets access to, built from the reasons and the supporting information.
     *
     * @var list<array{uuid: string, type: string}>
     */
    #[Locked]
    public array $permittedResources = [];

    /**
     * UUID of the legal entity the patient is transferred to.
     *
     * @var string
     */
    #[Locked]
    public string $performer = '';

    /**
     * UUID of the division the patient is transferred to.
     *
     * @var string
     */
    public string $locationReference = '';

    /**
     * Speciality of the employee the patient is transferred to.
     *
     * @var string
     */
    public string $performerType = '';

    /**
     * Service requests are based on the activities that request services.
     *
     * @return CarePlanActivityKind
     */
    public function activityKind(): CarePlanActivityKind
    {
        return CarePlanActivityKind::SERVICE_REQUEST;
    }

    /**
     * Requested service or group of services.
     *
     * @return array{uuid: string, type: string}
     */
    public function requestedProduct(): array
    {
        return ['uuid' => $this->serviceId, 'type' => $this->serviceType];
    }

    /**
     * Whether the service request transfers the patient to another legal entity.
     *
     * @return bool
     */
    public function isTransferOfCare(): bool
    {
        return $this->category === self::TRANSFER_OF_CARE;
    }

    /**
     * Whether the service request refers the patient to hospitalization, which requires the speciality of the performer.
     *
     * @return bool
     */
    public function isHospitalization(): bool
    {
        return $this->category === self::HOSPITALIZATION;
    }

    /**
     * Specialities of the performer eHealth accepts for a transfer or for hospitalization; none for the other categories.
     *
     * @return array<string, string>
     */
    public function performerSpecialityOptions(): array
    {
        $allowed = match (true) {
            $this->performer !== '' => config('ehealth.service_request.transfer_of_care_speciality_types'),
            $this->isHospitalization() => config('ehealth.service_request.hospitalization_speciality_types'),
            default => [],
        };

        return $allowed === []
            ? []
            : dictionary()->basics()->byName('SPECIALITY_TYPE')->asCodeDescription()->only($allowed)->all();
    }

    /**
     * Fill the episodes of care and diagnostic reports the performer gets access to: the episode of the encounter
     * when the service request has reasons, and the episodes and reports of the supporting information.
     * A service request for a laboratory procedure gives no access.
     *
     * @return void
     */
    public function fillPermittedResources(): void
    {
        $episodes = $this->reasonReference !== [] && $this->episodeUuid !== ''
            ? [['uuid' => $this->episodeUuid, 'type' => ResourceType::EPISODE_OF_CARE->value]]
            : [];
        $supporting = array_filter(
            $this->supportingInfo,
            static fn(array $resource): bool => in_array(
                $resource['type'] ?? null,
                [ResourceType::EPISODE_OF_CARE->value, ResourceType::DIAGNOSTIC_REPORT->value],
                true,
            ),
        );

        $this->permittedResources = $this->category === self::LABORATORY_PROCEDURE
            ? []
            : array_values(array_unique([...$episodes, ...$supporting], SORT_REGULAR));
    }

    /**
     * Fill the draft from the activity of a care plan: its service, program, quantity, grounds and scheduled period.
     *
     * @param  CarePlanActivity  $activity
     * @param  float|null  $remainingQuantity  Quantity left for new service requests, null when the activity sets none
     * @return void
     */
    public function fillFromActivity(CarePlanActivity $activity, ?float $remainingQuantity): void
    {
        $context = MedicalEventsRepository::serviceRequest()->activityContext($activity->uuid, $activity->carePlan->personId);
        $service = dictionary()->services()->flattened()->firstWhere('id', $activity->productUuid());

        $this->serviceId = (string) $activity->productUuid();
        $this->serviceType = $context['service_type'] ?? ResourceType::SERVICE->value;
        $this->category = $this->serviceType === ResourceType::SERVICE_GROUP->value
            ? ''
            : (ServiceSearch::requestCategory($service ?? []) ?? 'procedure');
        $this->quantity = min($remainingQuantity ?? 1.0, 1.0);
        $this->quantitySystem = $context['quantity_system'] ?? 'SERVICE_UNIT';
        $this->quantityCode = $context['quantity_code'] ?? 'PIECE';
        $this->programId = (string) ($context['program_id'] ?? '');
        $this->reasonReference = $activity->reasonReferences
            ->map(static fn(Identifier $identifier): array => [
                'uuid' => $identifier->value,
                'type' => DraftFormData::resourceType($identifier) ?: ResourceType::CONDITION->value,
            ])
            ->values()
            ->all();

        $scheduledPeriod = data_get(Repository::carePlanActivity()->getResource($activity), 'detail.scheduledPeriod', []);

        $this->fillPeriod(
            isset($scheduledPeriod['start'])
                ? CarbonImmutable::parse($scheduledPeriod['start'])->setTimezone(config('app.timezone'))
                : null,
            isset($scheduledPeriod['end'])
                ? CarbonImmutable::parse($scheduledPeriod['end'])->setTimezone(config('app.timezone'))
                : null,
        );
    }

    /**
     * Rules a service request based on the activity adds to the ones for storing: the service and the program
     * have to be the ones of the activity.
     *
     * @param  CarePlanActivity  $activity
     * @return array
     */
    public function rulesForActivity(CarePlanActivity $activity): array
    {
        $context = MedicalEventsRepository::serviceRequest()->activityContext($activity->uuid, $activity->carePlan->personId);
        $programId = (string) ($context['program_id'] ?? '');

        return [
            'serviceId' => ['required', 'uuid', Rule::in([(string) $activity->productUuid()])],
            'programId' => $programId === '' ? ['prohibited'] : ['required', Rule::in([$programId])],
        ];
    }

    /**
     * Rules a service request issued along with a new activity adds to the ones for storing: its period has to be within
     * the one of the care plan, and the care plan has no open activity for the service.
     *
     * @param  CarePlan  $carePlan
     * @return array
     */
    public function rulesForNewActivity(CarePlan $carePlan): array
    {
        return [
            ...parent::rulesForNewActivity($carePlan),
            'serviceId' => ['required', 'uuid', Rule::notIn($this->productsWithActivity($carePlan))],
        ];
    }

    /**
     * Active priorities of service requests.
     *
     * @return array<string, string>
     */
    public function priorityOptions(): array
    {
        return dictionary()->basics()->byName('SERVICE_REQUEST_PRIORITY')->asCodeDescription()->all();
    }

    /**
     * Rules the service request has to meet to be stored, either as a draft or before it is signed.
     * The reasons are conditions and observations only. A service request based on a care plan counts whole services.
     *
     * @param  list<string>  $divisionUuids  UUIDs of the divisions the patient can be transferred to
     * @param  list<string>  $specialities  Codes of the specialities the patient can be transferred to
     * @return array
     */
    public function rulesForStoring(array $divisionUuids = [], array $specialities = []): array
    {
        $isTransfer = $this->performer !== '';
        $reasonTypes = [ResourceType::CONDITION->value, ResourceType::OBSERVATION->value];
        $permittedTypes = [ResourceType::EPISODE_OF_CARE->value, ResourceType::DIAGNOSTIC_REPORT->value];

        return [
            ...$this->contextRules(),
            'intent' => ['required', 'in:order'],
            'serviceId' => ['required', 'uuid'],
            'serviceType' => ['required', Rule::in([ResourceType::SERVICE->value, ResourceType::SERVICE_GROUP->value])],
            'category' => [
                'required',
                'string',
                $isTransfer ? Rule::in([self::TRANSFER_OF_CARE]) : Rule::notIn([self::TRANSFER_OF_CARE]),
            ],
            'priority' => ['required', Rule::in(array_keys($this->priorityOptions()))],
            'quantity' => $this->basedOn === [] ? ['required', 'numeric', 'min:0.01'] : ['required', 'integer', 'min:1'],
            'quantityCode' => ['required', 'string'],
            ...$this->periodRules(),
            'programId' => ['nullable', 'uuid'],
            'note' => ['nullable', 'string'],
            'patientInstruction' => ['nullable', 'string'],
            'informWith' => ['nullable', 'uuid'],
            'reasonReference' => ['array'],
            'reasonReference.*.uuid' => ['required', 'uuid'],
            'reasonReference.*.type' => ['required', Rule::in($reasonTypes)],
            'supportingInfo' => ['array'],
            'supportingInfo.*.uuid' => ['required', 'uuid'],
            'supportingInfo.*.type' => ['required', Rule::in([...$reasonTypes, ...$permittedTypes])],
            'permittedResources' => ['array'],
            'permittedResources.*.uuid' => ['required', 'uuid'],
            'permittedResources.*.type' => ['required', Rule::in($permittedTypes)],
            'performer' => ['nullable', 'uuid'],
            'locationReference' => $isTransfer ? ['required', Rule::in($divisionUuids)] : ['exclude'],
            'performerType' => match (true) {
                $isTransfer => ['nullable', Rule::in($specialities)],
                $this->isHospitalization() => ['required', Rule::in(array_keys($this->performerSpecialityOptions()))],
                default => ['exclude'],
            },
        ];
    }

    /**
     * Rules a stored draft has to meet before it is signed. Its division and speciality were checked when it was stored.
     *
     * @return array
     */
    public function rulesForSubmission(): array
    {
        return $this->rulesForStoring(array_filter([$this->locationReference]), array_filter([$this->performerType]));
    }

    /**
     * Localized names of the fields for validation errors.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'serviceId' => __('encounters.service'),
            'category' => __('forms.category'),
            'priority' => __('encounters.priority'),
            'quantity' => __('care-plan.quantity'),
            'startedAt' => __('forms.start_date'),
            'startTime' => __('referrals.period_fields.start_time'),
            'endedAt' => __('forms.end_date'),
            'endTime' => __('referrals.period_fields.end_time'),
            'note' => __('referrals.registry.note'),
            'patientInstruction' => __('referrals.registry.patient_instruction'),
            'informWith' => __('referrals.inform_patient'),
            'locationReference' => __('encounters.referral_performer_division'),
            'performerType' => __('encounters.referral_performer_speciality'),
            'knedp' => __('forms.knedp'),
            'keyContainer' => __('forms.key_container'),
            'password' => __('forms.password'),
        ];
    }

    /**
     * Messages of the rules the user cannot fix in the field itself.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'encounterUuid.required' => __('referrals.encounter_required'),
            'serviceId.in' => __('referrals.activity_service_mismatch'),
            'serviceId.not_in' => __('referrals.activity_already_exists'),
            'startedAt.after_or_equal' => __('referrals.period_outside_care_plan'),
            'endedAt.before_or_equal' => __('referrals.period_outside_care_plan'),
            'programId.required' => __('referrals.activity_program_mismatch'),
            'programId.in' => __('referrals.activity_program_mismatch'),
            'programId.prohibited' => __('referrals.activity_program_mismatch'),
            'requesterEmployeeUuid.required' => __('care-plan.referral_author_unavailable'),
            'requesterLegalEntityUuid.required' => __('care-plan.referral_author_unavailable'),
            'category.not_in' => __('referrals.transfer_requires_discharge'),
            'reasonReference.*.type.in' => __('referrals.reason_reference_type_invalid'),
            'locationReference.required' => __('referrals.transfer_division_required'),
            'locationReference.in' => __('referrals.transfer_division_required'),
        ];
    }
}
