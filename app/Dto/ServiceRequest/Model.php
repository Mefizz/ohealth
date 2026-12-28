<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Quantity\Model as QuantityModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\LocalDateTime;
use App\Enums\Person\ServiceRequestStatus;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Draft form or validated eHealth response of a service request mapped to model attributes, which are then mapped to the model.
 * ServiceRequestDetails is used for mapping eHealth response data, ServiceRequestDraftForm is used for mapping a draft.
 * Properties without a mapping for the source keep their defaults, so a draft keeps the draft status.
 * Every property stored on the service request has a #[Map] for the model, since Eloquent attributes are not declared
 * properties and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The concepts, the references, the quantities and the period have none, since they are stored as related records.
 */
#[Map(source: ServiceRequestDetails::class)]
#[Map(source: ServiceRequestDraftForm::class)]
#[Map(target: ServiceRequestRequest::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'uuid', if: new SourceClass(ServiceRequestDraftForm::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $uuid;

    #[Map(source: '[status]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $status = ServiceRequestStatus::DRAFT->value;

    #[Map(source: '[status]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $clinicalStatus = ServiceRequestStatus::DRAFT->value;

    #[Map(source: '[program_processing_status]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $programProcessingStatus = null;

    #[Map(source: '[requisition]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $requestNumber = null;

    #[Map(source: '[inserted_at?]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $authoredOn = null;

    #[Map(source: '[code][identifier][value]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'serviceId', if: new SourceClass(ServiceRequestDraftForm::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $serviceId;

    #[Map(source: '[program?][identifier][value]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'programId', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $programId = null;

    #[Map(source: '[quantity?][value]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'quantity', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'quantityValue'])]
    #[Map(target: 'quantity', if: new TargetClass(ServiceRequestRequest::class))]
    public int|float|null $quantityValue = null;

    #[Map(source: '[note]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'note', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $note = null;

    #[Map(source: '[patient_instruction]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'patientInstruction', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $patientInstruction = null;

    #[Map(source: '[explanatory_letter]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $explanatoryLetter = null;

    #[Map(source: '[inform_with?][auth_method_id]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'informWith', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $informWith = null;

    #[Map(source: '[occurrence_period?][start]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'startedAt', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'startedAt'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $startedAt = null;

    #[Map(source: '[occurrence_period?][end]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'endedAt', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'endedAt'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $endedAt = null;

    #[Map(source: '[occurrence_date_time]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $occurrenceDateTime = null;

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[supporting_info]', if: new SourceClass(ServiceRequestDetails::class), transform: [self::class, 'resources'])]
    #[Map(source: 'supportingInfo', if: new SourceClass(ServiceRequestDraftForm::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public array $supportingInfo = [];

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[reason_reference]', if: new SourceClass(ServiceRequestDetails::class), transform: [self::class, 'resources'])]
    #[Map(source: 'reasonReference', if: new SourceClass(ServiceRequestDraftForm::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public array $reasonReference = [];

    #[Map(source: '[intent]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'intent', if: new SourceClass(ServiceRequestDraftForm::class))]
    public string $intentCode;

    #[Map(source: '[priority]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(source: 'priority', if: new SourceClass(ServiceRequestDraftForm::class))]
    public ?string $priorityCode = null;

    #[Map(source: '[category]', if: new SourceClass(ServiceRequestDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    #[Map(source: 'category', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'category'])]
    public ?CodeableConceptModel $categoryConcept = null;

    #[Map(source: '[performer_type]', if: new SourceClass(ServiceRequestDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    #[Map(source: 'performerType', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'performerType'])]
    public ?CodeableConceptModel $performerTypeConcept = null;

    #[Map(source: '[status_reason]', if: new SourceClass(ServiceRequestDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $statusReasonConcept = null;

    #[Map(source: '[quantity]', if: new SourceClass(ServiceRequestDetails::class), transform: [QuantityModel::class, 'map'])]
    #[Map(source: 'quantity', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'quantity'])]
    public ?QuantityModel $quantityQuantity = null;

    #[Map(source: '[remaining_quantity]', if: new SourceClass(ServiceRequestDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $remainingQuantity = null;

    #[Map(source: '[code]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'serviceId', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'service'])]
    public ReferenceModel $codeReference;

    #[Map(source: '[program]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'programId', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'medicalProgram'])]
    public ?ReferenceModel $programReference = null;

    #[Map(source: '[subject]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'patientUuid', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'patient'])]
    public ?ReferenceModel $subjectReference = null;

    #[Map(source: '[context]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'encounterUuid', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'encounter'])]
    public ?ReferenceModel $contextReference = null;

    #[Map(source: '[requester_employee]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'requesterEmployeeUuid', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'employee'])]
    public ?ReferenceModel $requesterEmployee = null;

    #[Map(source: '[requester_legal_entity]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'requesterLegalEntityUuid', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'legalEntity'])]
    public ?ReferenceModel $requesterLegalEntity = null;

    #[Map(source: '[performer]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'performer', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'performer'])]
    public ?ReferenceModel $performerReference = null;

    #[Map(source: '[location_reference]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'locationReference', if: new SourceClass(ServiceRequestDraftForm::class), transform: [self::class, 'location'])]
    public ?ReferenceModel $locationReference = null;

    /** @var list<ReferenceModel> */
    #[Map(source: '[based_on]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'basedOn', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    public array $basedOnReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[supporting_info]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'supportingInfo', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    public array $supportingInfoReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[reason_reference]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'reasonReference', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    public array $reasonReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[permitted_resources]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'permittedResources', if: new SourceClass(ServiceRequestDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    public array $permittedReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[specimens]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $specimenReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[focus]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $focusReferences = [];

    /**
     * UUIDs and types of the referenced resources, which the pages show without loading the references.
     *
     * @param  list<array{identifier: array}>|null  $references
     * @return list<array{uuid: string, type: string}>
     */
    public static function resources(?array $references): array
    {
        return array_map(static fn (array $reference): array => [
            'uuid' => $reference['identifier']['value'],
            'type' => $reference['identifier']['type']['coding'][0]['code'],
        ], $references ?? []);
    }

    /**
     * Value the user entered, null when the field is left empty.
     *
     * @param  string  $value
     * @return string|null
     */
    public static function filled(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /**
     * Number of services from the form.
     *
     * @param  int|float|string  $quantity
     * @return float
     */
    public static function quantityValue(int|float|string $quantity): float
    {
        return (float) $quantity;
    }

    /**
     * Number of services from the form in the units it is counted in.
     *
     * @param  int|float|string  $quantity
     * @param  ServiceRequestDraftForm  $form
     * @return QuantityModel|null
     */
    public static function quantity(int|float|string $quantity, ServiceRequestDraftForm $form): ?QuantityModel
    {
        return QuantityModel::map([
            'value' => (float) $quantity,
            'system' => $form->quantitySystem,
            'code' => $form->quantityCode,
        ]);
    }

    /**
     * Start of the period from the form as an ISO 8601 date-time in UTC.
     *
     * @param  string  $startedAt
     * @param  ServiceRequestDraftForm  $form
     * @return string
     */
    public static function startedAt(string $startedAt, ServiceRequestDraftForm $form): string
    {
        return LocalDateTime::toUtc($startedAt, $form->startTime);
    }

    /**
     * End of the period from the form as an ISO 8601 date-time in UTC.
     *
     * @param  string  $endedAt
     * @param  ServiceRequestDraftForm  $form
     * @return string
     */
    public static function endedAt(string $endedAt, ServiceRequestDraftForm $form): string
    {
        return LocalDateTime::toUtc($endedAt, $form->endTime);
    }

    /**
     * Category code from the form as a codeable concept of the service request categories dictionary.
     *
     * @param  string  $category
     * @return CodeableConceptModel|null
     */
    public static function category(string $category): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'eHealth/SNOMED/service_request_categories', 'code' => $category]]]);
    }

    /**
     * Speciality of the performer as a codeable concept, null unless the patient is transferred to another legal entity
     * or referred to hospitalization, or when no speciality is selected.
     *
     * @param  string  $performerType
     * @param  ServiceRequestDraftForm  $form
     * @return CodeableConceptModel|null
     */
    public static function performerType(string $performerType, ServiceRequestDraftForm $form): ?CodeableConceptModel
    {
        return ($form->isTransferOfCare() || $form->isHospitalization()) && $performerType !== ''
            ? CodeableConceptModel::map(['coding' => [['system' => 'SPECIALITY_TYPE', 'code' => $performerType]]])
            : null;
    }

    /**
     * Reference to the requested service or group of services.
     *
     * @param  string  $serviceId
     * @param  ServiceRequestDraftForm  $form
     * @return ReferenceModel
     */
    public static function service(string $serviceId, ServiceRequestDraftForm $form): ReferenceModel
    {
        return ReferenceModel::service($serviceId, $form->serviceType);
    }

    /**
     * Reference to the selected medical program, null when none is selected.
     *
     * @param  string  $programId
     * @return ReferenceModel|null
     */
    public static function medicalProgram(string $programId): ?ReferenceModel
    {
        return $programId === '' ? null : ReferenceModel::medicalProgram($programId);
    }

    /**
     * Reference to the legal entity the patient is transferred to, null for the other categories.
     *
     * @param  string  $performer
     * @param  ServiceRequestDraftForm  $form
     * @return ReferenceModel|null
     */
    public static function performer(string $performer, ServiceRequestDraftForm $form): ?ReferenceModel
    {
        return $form->isTransferOfCare() ? ReferenceModel::legalEntity($performer) : null;
    }

    /**
     * Reference to the division the patient is transferred to, null for the other categories.
     *
     * @param  string  $location
     * @param  ServiceRequestDraftForm  $form
     * @return ReferenceModel|null
     */
    public static function location(string $location, ServiceRequestDraftForm $form): ?ReferenceModel
    {
        return $form->isTransferOfCare() ? ReferenceModel::division($location) : null;
    }
}
