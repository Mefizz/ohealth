<?php

declare(strict_types=1);

namespace App\Dto\MedicationRequestRequest;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\DosageInstruction\Model as DosageInstructionModel;
use App\Dto\Quantity\Model as QuantityModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Enums\Person\MedicationRequestStatus;
use App\Livewire\MedicationRequestRequest\Forms\MedicationRequestDraftForm;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Draft form or validated eHealth response of a prescription, or of a request to issue it, mapped to model attributes,
 * which are then mapped to the model.
 * Properties without a mapping for the source keep their defaults, so a draft keeps the draft status.
 * Every property stored on the record has a #[Map] for the model, since Eloquent attributes are not declared properties.
 * The concepts, the references, the quantities and the dosage have none, since they are stored as related records.
 */
#[Map(source: MedicationRequestDetails::class)]
#[Map(source: MedicationRequestDraftForm::class)]
#[Map(target: MedicationRequestRequest::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'uuid', if: new SourceClass(MedicationRequestDraftForm::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public string $uuid;

    #[Map(source: '[status]', if: new SourceClass(MedicationRequestDetails::class), transform: 'strtolower')]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public string $status = MedicationRequestStatus::DRAFT->value;

    #[Map(source: '[request_number?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $requestNumber = null;

    #[Map(source: '[created_at]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $authoredOn = null;

    #[Map(source: '[started_at]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'startedAt', if: new SourceClass(MedicationRequestDraftForm::class), transform: [Ehealth::class, 'date'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public string $startedAt;

    #[Map(source: '[ended_at]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'startedAt', if: new SourceClass(MedicationRequestDraftForm::class), transform: [Ehealth::class, 'endedAt'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public string $endedAt;

    #[Map(source: '[dispense_valid_from?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $dispenseValidFrom = null;

    #[Map(source: '[dispense_valid_to?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $dispenseValidTo = null;

    #[Map(source: '[medication_info][medication_id]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'medicationId', if: new SourceClass(MedicationRequestDraftForm::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public string $medicationId;

    #[Map(source: '[medication_info][medication_qty]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'quantity', if: new SourceClass(MedicationRequestDraftForm::class), transform: [Ehealth::class, 'number'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public int|float $medicationQty;

    #[Map(source: '[medical_program?][id]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'programId', if: new SourceClass(MedicationRequestDraftForm::class), transform: [Ehealth::class, 'medicalProgram'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $medicationProgramId = null;

    #[Map(source: '[note?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'note', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $note = null;

    #[Map(source: '[inform_with?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'informWith', if: new SourceClass(MedicationRequestDraftForm::class), transform: [Ehealth::class, 'informWith'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $informWith = null;

    #[Map(source: '[rejected_at?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $rejectedAt = null;

    #[Map(source: '[reject_reason?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $rejectReason = null;

    #[Map(source: '[reject_reason_code?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $rejectReasonCode = null;

    #[Map(source: '[blocked_to?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $blockedTo = null;

    #[Map(source: '[block_reason?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $blockReason = null;

    #[Map(source: '[block_reason_code?]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public ?string $blockReasonCode = null;

    /**
     * Response the lists take the names of the medication and the medical program from.
     *
     * @var array<string, mixed>
     */
    #[Map(source: '[id]', if: new SourceClass(MedicationRequestDetails::class), transform: [self::class, 'response'])]
    #[Map(source: 'medicationName', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'names'])]
    #[Map(if: new TargetClass(MedicationRequestRequest::class))]
    public array $ehealthPayload = [];

    #[Map(source: '[intent]', if: new SourceClass(MedicationRequestDetails::class))]
    #[Map(source: 'intent', if: new SourceClass(MedicationRequestDraftForm::class))]
    public string $intentCode;

    #[Map(source: '[priority?]', if: new SourceClass(MedicationRequestDetails::class))]
    public ?string $priorityCode = null;

    #[Map(source: '[category]', if: new SourceClass(MedicationRequestDetails::class), transform: [self::class, 'category'])]
    #[Map(source: 'category', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'category'])]
    public CodeableConceptModel $categoryConcept;

    #[Map(source: '[container_dosage?]', if: new SourceClass(MedicationRequestDetails::class), transform: [QuantityModel::class, 'map'])]
    #[Map(source: 'containerVolume', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'containerDosage'])]
    public ?QuantityModel $containerQuantity = null;

    #[Map(source: '[person?][id]', if: new SourceClass(MedicationRequestDetails::class), transform: [self::class, 'patient'])]
    #[Map(source: 'patientUuid', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'patient'])]
    public ?ReferenceModel $subject = null;

    #[Map(source: '[employee][id]', if: new SourceClass(MedicationRequestDetails::class), transform: [ReferenceModel::class, 'employee'])]
    #[Map(source: 'requesterEmployeeUuid', if: new SourceClass(MedicationRequestDraftForm::class), transform: [ReferenceModel::class, 'employee'])]
    public ReferenceModel $requester;

    #[Map(source: '[legal_entity][id]', if: new SourceClass(MedicationRequestDetails::class), transform: [ReferenceModel::class, 'legalEntity'])]
    #[Map(source: 'requesterLegalEntityUuid', if: new SourceClass(MedicationRequestDraftForm::class), transform: [ReferenceModel::class, 'legalEntity'])]
    public ReferenceModel $managingOrganization;

    #[Map(source: '[division][id]', if: new SourceClass(MedicationRequestDetails::class), transform: [ReferenceModel::class, 'division'])]
    #[Map(source: 'divisionUuid', if: new SourceClass(MedicationRequestDraftForm::class), transform: [ReferenceModel::class, 'division'])]
    public ReferenceModel $division;

    #[Map(source: '[medication_info]', if: new SourceClass(MedicationRequestDetails::class), transform: [self::class, 'medicationInfo'])]
    #[Map(source: 'medicationId', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'medication'])]
    public ReferenceModel $medicationReference;

    #[Map(source: '[medical_program?][id]', if: new SourceClass(MedicationRequestDetails::class), transform: [self::class, 'program'])]
    #[Map(source: 'programId', if: new SourceClass(MedicationRequestDraftForm::class), transform: [self::class, 'chosenProgram'])]
    public ?ReferenceModel $program = null;

    #[Map(source: '[context]', if: new SourceClass(MedicationRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'encounterUuid', if: new SourceClass(MedicationRequestDraftForm::class), transform: [ReferenceModel::class, 'encounter'])]
    public ?ReferenceModel $context = null;

    #[Map(source: '[prior_prescription?]', if: new SourceClass(MedicationRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $priorPrescription = null;

    #[Map(source: '[blocked_by_legal_entity?][id]', if: new SourceClass(MedicationRequestDetails::class), transform: [self::class, 'blockedBy'])]
    public ?ReferenceModel $blockedByLegalEntity = null;

    /** @var list<ReferenceModel> */
    #[Map(source: '[based_on?]', if: new SourceClass(MedicationRequestDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'basedOn', if: new SourceClass(MedicationRequestDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    public array $basedOn = [];

    /** @var list<DosageInstructionModel> */
    #[Map(source: '[dosage_instruction]', if: new SourceClass(MedicationRequestDetails::class), transform: [DosageInstructionModel::class, 'mapMany'])]
    #[Map(source: 'signature', if: new SourceClass(MedicationRequestDraftForm::class), transform: [DosageInstructionModel::class, 'fromForm'])]
    public array $dosageInstructions = [];

    /**
     * Set the patient, whom eHealth may leave out of a response.
     *
     * @param  string  $patientUuid
     * @return self
     */
    public function withPatient(string $patientUuid): self
    {
        $this->subject ??= ReferenceModel::patient($patientUuid);

        return $this;
    }

    /**
     * References of the record by the fields they are stored under.
     *
     * @return array<string, list<ReferenceModel>>
     */
    public function references(): array
    {
        return [
            ...array_map(static fn(?ReferenceModel $reference): array => array_values(array_filter([$reference])), [
                'subject' => $this->subject,
                'requester' => $this->requester,
                'managingOrganization' => $this->managingOrganization,
                'division' => $this->division,
                'medicationReference' => $this->medicationReference,
                'program' => $this->program,
                'context' => $this->context,
                'priorPrescription' => $this->priorPrescription,
                'blockedByLegalEntity' => $this->blockedByLegalEntity,
            ]),
            'basedOn' => $this->basedOn,
        ];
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
     * Validated response.
     *
     * @param  string  $id
     * @param  MedicationRequestDetails  $details
     * @return array<string, mixed>
     */
    public static function response(string $id, MedicationRequestDetails $details): array
    {
        return $details->toArray();
    }

    /**
     * Names of the medication and the medical program of a draft, in the structure of the eHealth response.
     *
     * @param  string  $medicationName
     * @param  MedicationRequestDraftForm  $form
     * @return array<string, mixed>
     */
    public static function names(string $medicationName, MedicationRequestDraftForm $form): array
    {
        return ['medication_info' => ['medication_name' => $medicationName], 'medical_program' => ['name' => $form->programName()]];
    }

    /**
     * Category code as a codeable concept of the medication request categories dictionary.
     *
     * @param  string  $category
     * @return CodeableConceptModel|null
     */
    public static function category(string $category): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'MEDICATION_REQUEST_CATEGORY', 'code' => $category]]]);
    }

    /**
     * Volume of the primary package from the form, null when it is not chosen.
     *
     * @param  string  $volume
     * @param  MedicationRequestDraftForm  $form
     * @return QuantityModel|null
     */
    public static function containerDosage(string $volume, MedicationRequestDraftForm $form): ?QuantityModel
    {
        return QuantityModel::map(Ehealth::containerDosage($volume, $form));
    }

    /**
     * Reference to the patient, null when the response has none.
     *
     * @param  string|null  $patientUuid
     * @return ReferenceModel|null
     */
    public static function patient(?string $patientUuid): ?ReferenceModel
    {
        return $patientUuid === null ? null : ReferenceModel::patient($patientUuid);
    }

    /**
     * Reference to the medication of a response.
     *
     * @param  array{medication_id: string, medication_name: string}  $medicationInfo
     * @return ReferenceModel
     */
    public static function medicationInfo(array $medicationInfo): ReferenceModel
    {
        return ReferenceModel::medication($medicationInfo['medication_id'], $medicationInfo['medication_name']);
    }

    /**
     * Reference to the medication chosen in the form.
     *
     * @param  string  $medicationId
     * @param  MedicationRequestDraftForm  $form
     * @return ReferenceModel
     */
    public static function medication(string $medicationId, MedicationRequestDraftForm $form): ReferenceModel
    {
        return ReferenceModel::medication($medicationId, $form->medicationName);
    }

    /**
     * Reference to the medical program, null when the response has none.
     *
     * @param  string|null  $programId
     * @return ReferenceModel|null
     */
    public static function program(?string $programId): ?ReferenceModel
    {
        return $programId === null ? null : ReferenceModel::medicalProgram($programId);
    }

    /**
     * Reference to the medical program of the form, the default one when none is chosen.
     *
     * @param  string  $programId
     * @param  MedicationRequestDraftForm  $form
     * @return ReferenceModel
     */
    public static function chosenProgram(string $programId, MedicationRequestDraftForm $form): ReferenceModel
    {
        return ReferenceModel::medicalProgram($form->effectiveProgramId());
    }

    /**
     * Reference to the legal entity that blocked the prescription, null when it is not blocked.
     *
     * @param  string|null  $legalEntityUuid
     * @return ReferenceModel|null
     */
    public static function blockedBy(?string $legalEntityUuid): ?ReferenceModel
    {
        return $legalEntityUuid === null ? null : ReferenceModel::legalEntity($legalEntityUuid);
    }
}
