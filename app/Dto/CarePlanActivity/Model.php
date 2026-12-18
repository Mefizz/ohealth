<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Quantity\Model as QuantityModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Models\CarePlanActivity;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Validated eHealth response of a care plan activity mapped to model attributes, which are then mapped to the activity model.
 * Every property stored on the activity has a #[Map] for the model, since Eloquent attributes are not declared properties
 * and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The concepts, the references, the quantities and the period have none, since they are stored as related records.
 */
#[Map(source: CarePlanActivityDetails::class)]
#[Map(target: CarePlanActivity::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public string $uuid;

    #[Map(source: '[detail][kind]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public string $kind;

    #[Map(source: '[detail][status]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public string $status;

    #[Map(source: '[detail][description]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public ?string $description = null;

    #[Map(source: '[detail][do_not_perform]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public bool $doNotPerform = false;

    #[Map(source: '[detail][remaining_quantity_type]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public ?string $remainingQuantityType = null;

    #[Map(source: '[detail][scheduled_timing]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public ?array $scheduledTiming = null;

    #[Map(source: '[detail][scheduled_string]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public ?string $scheduledString = null;

    #[Map(source: '[detail][scheduled_period?][start]', if: new SourceClass(CarePlanActivityDetails::class))]
    public ?string $periodStart = null;

    #[Map(source: '[detail][scheduled_period?][end]', if: new SourceClass(CarePlanActivityDetails::class))]
    public ?string $periodEnd = null;

    #[Map(source: '[care_plan]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ReferenceModel $carePlanReference;

    #[Map(source: '[detail][product_reference]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $productReference = null;

    #[Map(source: '[detail][location]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $location = null;

    #[Map(source: '[detail][performer]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $performer = null;

    #[Map(source: '[detail][program]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $program = null;

    #[Map(source: '[detail][product_codeable_concept]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $productConcept = null;

    #[Map(source: '[detail][status_reason]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $statusReasonConcept = null;

    #[Map(source: '[detail][quantity]', if: new SourceClass(CarePlanActivityDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $quantity = null;

    #[Map(source: '[detail][daily_amount]', if: new SourceClass(CarePlanActivityDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $dailyAmount = null;

    #[Map(source: '[detail][remaining_quantity]', if: new SourceClass(CarePlanActivityDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $remainingQuantity = null;

    /** @var list<ReferenceModel> */
    #[Map(source: '[author]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $authorReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[detail][reason_reference]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $reasonReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[outcome_reference]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $outcomeReferences = [];

    /** @var list<CodeableConceptModel> */
    #[Map(source: '[detail][reason_code]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'mapMany'])]
    public array $reasonConcepts = [];

    /** @var list<CodeableConceptModel> */
    #[Map(source: '[detail][goal]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'mapMany'])]
    public array $goalConcepts = [];

    /** @var list<CodeableConceptModel> */
    #[Map(source: '[outcome_codeable_concept]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'mapMany'])]
    public array $outcomeConcepts = [];
}
