<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Quantity\Model as QuantityModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Validated eHealth response of a service request mapped to model attributes, which are then mapped to the model.
 * Every property stored on the service request has a #[Map] for the model, since Eloquent attributes are not declared
 * properties and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The concepts, the references, the quantities and the period have none, since they are stored as related records.
 */
#[Map(source: ServiceRequestDetails::class)]
#[Map(target: ServiceRequestRequest::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $uuid;

    #[Map(source: '[status]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $status;

    #[Map(source: '[status]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $clinicalStatus;

    #[Map(source: '[program_processing_status]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $programProcessingStatus = null;

    #[Map(source: '[requisition]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $requestNumber = null;

    #[Map(source: '[code][identifier][value]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public string $serviceId;

    #[Map(source: '[program?][identifier][value]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $programId = null;

    #[Map(source: '[quantity?][value]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(target: 'quantity', if: new TargetClass(ServiceRequestRequest::class))]
    public int|float|null $quantityValue = null;

    #[Map(source: '[note]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $note = null;

    #[Map(source: '[patient_instruction]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $patientInstruction = null;

    #[Map(source: '[explanatory_letter]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $explanatoryLetter = null;

    #[Map(source: '[inform_with?][auth_method_id]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $informWith = null;

    #[Map(source: '[occurrence_period?][start]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $startedAt = null;

    #[Map(source: '[occurrence_period?][end]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $endedAt = null;

    #[Map(source: '[occurrence_date_time]', if: new SourceClass(ServiceRequestDetails::class))]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public ?string $occurrenceDateTime = null;

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[supporting_info]', if: new SourceClass(ServiceRequestDetails::class), transform: [self::class, 'resources'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public array $supportingInfo = [];

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[reason_reference]', if: new SourceClass(ServiceRequestDetails::class), transform: [self::class, 'resources'])]
    #[Map(if: new TargetClass(ServiceRequestRequest::class))]
    public array $reasonReference = [];

    #[Map(source: '[intent]', if: new SourceClass(ServiceRequestDetails::class))]
    public string $intentCode;

    #[Map(source: '[priority]', if: new SourceClass(ServiceRequestDetails::class))]
    public ?string $priorityCode = null;

    #[Map(source: '[category]', if: new SourceClass(ServiceRequestDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $categoryConcept = null;

    #[Map(source: '[performer_type]', if: new SourceClass(ServiceRequestDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $performerTypeConcept = null;

    #[Map(source: '[status_reason]', if: new SourceClass(ServiceRequestDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $statusReasonConcept = null;

    #[Map(source: '[quantity]', if: new SourceClass(ServiceRequestDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $quantityQuantity = null;

    #[Map(source: '[remaining_quantity]', if: new SourceClass(ServiceRequestDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $remainingQuantity = null;

    #[Map(source: '[code]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ReferenceModel $codeReference;

    #[Map(source: '[program]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $programReference = null;

    #[Map(source: '[subject]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $subjectReference = null;

    #[Map(source: '[context]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $contextReference = null;

    #[Map(source: '[requester_employee]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $requesterEmployee = null;

    #[Map(source: '[requester_legal_entity]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $requesterLegalEntity = null;

    #[Map(source: '[performer]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $performerReference = null;

    #[Map(source: '[location_reference]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $locationReference = null;

    /** @var list<ReferenceModel> */
    #[Map(source: '[based_on]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $basedOnReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[supporting_info]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $supportingInfoReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[reason_reference]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $reasonReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[permitted_resources]', if: new SourceClass(ServiceRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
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
}
