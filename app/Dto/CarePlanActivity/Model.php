<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Quantity\Model as QuantityModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\LocalDateTime;
use App\Enums\CarePlanStatus;
use App\Enums\ResourceType;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityDraftForm;
use App\Livewire\ClinicalRequest\Forms\ClinicalRequestDraftForm;
use App\Models\CarePlanActivity;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Validated eHealth response of a care plan activity, the draft of an activity or the draft of a request issued along
 * with a new activity mapped to model attributes, which are then mapped to the activity model.
 * Properties without a mapping for the source keep their defaults, so an activity of a draft keeps the draft status.
 * Every property stored on the activity has a #[Map] for the model, since Eloquent attributes are not declared properties
 * and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The concepts, the references, the quantities and the period have none, since they are stored as related records.
 */
#[Map(source: CarePlanActivityDetails::class)]
#[Map(source: ClinicalRequestDraftForm::class)]
#[Map(source: CarePlanActivityDraftForm::class)]
#[Map(target: CarePlanActivity::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(source: 'basedOn', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'activityUuid'])]
    #[Map(source: 'uuid', if: new SourceClass(CarePlanActivityDraftForm::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public string $uuid;

    #[Map(source: '[detail][kind]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(source: 'uuid', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'kind'])]
    #[Map(source: 'uuid', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'draftKind'])]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public string $kind;

    #[Map(source: '[detail][status]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(if: new TargetClass(CarePlanActivity::class))]
    public string $status = CarePlanStatus::DRAFT->value;

    #[Map(source: '[detail][description]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(source: 'description', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'text'])]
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
    #[Map(source: 'startedAt', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'periodStart'])]
    #[Map(source: 'startedAt', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'draftStart'])]
    public ?string $periodStart = null;

    #[Map(source: '[detail][scheduled_period?][end]', if: new SourceClass(CarePlanActivityDetails::class))]
    #[Map(source: 'endedAt', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'periodEnd'])]
    #[Map(source: 'endedAt', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'draftEnd'])]
    public ?string $periodEnd = null;

    #[Map(source: '[care_plan]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'basedOn', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'carePlan'])]
    #[Map(source: 'carePlanUuid', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'carePlanOfDraft'])]
    public ReferenceModel $carePlanReference;

    #[Map(source: '[detail][product_reference]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'uuid', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'product'])]
    #[Map(source: 'productId', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'productOfDraft'])]
    public ?ReferenceModel $productReference = null;

    #[Map(source: '[detail][location]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $location = null;

    #[Map(source: '[detail][performer]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $performer = null;

    #[Map(source: '[detail][program]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'programId', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'medicalProgram'])]
    #[Map(source: 'programId', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'medicalProgram'])]
    public ?ReferenceModel $program = null;

    #[Map(source: '[detail][product_codeable_concept]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    #[Map(source: 'uuid', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'conceptOfDraft'])]
    public ?CodeableConceptModel $productConcept = null;

    #[Map(source: '[detail][status_reason]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $statusReasonConcept = null;

    #[Map(source: '[detail][quantity]', if: new SourceClass(CarePlanActivityDetails::class), transform: [QuantityModel::class, 'map'])]
    #[Map(source: 'quantity', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'plannedQuantity'])]
    #[Map(source: 'quantity', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'quantityOfDraft'])]
    public ?QuantityModel $quantity = null;

    #[Map(source: '[detail][daily_amount]', if: new SourceClass(CarePlanActivityDetails::class), transform: [QuantityModel::class, 'map'])]
    #[Map(source: 'uuid', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'dailyAmountOfDraft'])]
    public ?QuantityModel $dailyAmount = null;

    #[Map(source: '[detail][remaining_quantity]', if: new SourceClass(CarePlanActivityDetails::class), transform: [QuantityModel::class, 'map'])]
    public ?QuantityModel $remainingQuantity = null;

    /** @var list<ReferenceModel> */
    #[Map(source: '[author]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'requesterEmployeeUuid', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [self::class, 'authors'])]
    #[Map(source: 'authorUuid', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'authors'])]
    public array $authorReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[detail][reason_reference]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'reasonReference', if: new SourceClass(ClinicalRequestDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    #[Map(source: 'reasonReference', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [ReferenceModel::class, 'resources'])]
    public array $reasonReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[outcome_reference]', if: new SourceClass(CarePlanActivityDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    public array $outcomeReferences = [];

    /** @var list<CodeableConceptModel> */
    #[Map(source: '[detail][reason_code]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'mapMany'])]
    public array $reasonConcepts = [];

    /** @var list<CodeableConceptModel> */
    #[Map(source: '[detail][goal]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'mapMany'])]
    #[Map(source: 'goal', if: new SourceClass(CarePlanActivityDraftForm::class), transform: [self::class, 'goals'])]
    public array $goalConcepts = [];

    /** @var list<CodeableConceptModel> */
    #[Map(source: '[outcome_codeable_concept]', if: new SourceClass(CarePlanActivityDetails::class), transform: [CodeableConceptModel::class, 'mapMany'])]
    public array $outcomeConcepts = [];

    /**
     * UUID of the new activity the request is based on.
     *
     * @param  list<array{uuid: string, type: string}>  $basedOn
     * @return string
     */
    public static function activityUuid(array $basedOn): string
    {
        return array_column($basedOn, 'uuid', 'type')[ResourceType::ACTIVITY->value];
    }

    /**
     * Reference to the care plan the new activity is added to.
     *
     * @param  list<array{uuid: string, type: string}>  $basedOn
     * @return ReferenceModel
     */
    public static function carePlan(array $basedOn): ReferenceModel
    {
        return ReferenceModel::resources(array_values(array_filter(
            $basedOn,
            static fn(array $resource): bool => $resource['type'] === ResourceType::CARE_PLAN->value,
        )))[0];
    }

    /**
     * Kind of the activity the request is issued along with.
     *
     * @param  string  $uuid
     * @param  ClinicalRequestDraftForm  $form
     * @return string
     */
    public static function kind(string $uuid, ClinicalRequestDraftForm $form): string
    {
        return $form->activityKind()->value;
    }

    /**
     * Reference to the requested service, medication or device.
     *
     * @param  string  $uuid
     * @param  ClinicalRequestDraftForm  $form
     * @return ReferenceModel
     */
    public static function product(string $uuid, ClinicalRequestDraftForm $form): ReferenceModel
    {
        return ReferenceModel::resources([$form->requestedProduct()])[0];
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
     * Quantity of the request, which the activity is planned for, in the units it is counted in.
     *
     * @param  int|float|string  $quantity
     * @param  ClinicalRequestDraftForm  $form
     * @return QuantityModel|null
     */
    public static function plannedQuantity(int|float|string $quantity, ClinicalRequestDraftForm $form): ?QuantityModel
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
     * @param  ClinicalRequestDraftForm  $form
     * @return string
     */
    public static function periodStart(string $startedAt, ClinicalRequestDraftForm $form): string
    {
        return LocalDateTime::toUtc($startedAt, $form->startTime);
    }

    /**
     * End of the period from the form as an ISO 8601 date-time in UTC.
     *
     * @param  string  $endedAt
     * @param  ClinicalRequestDraftForm  $form
     * @return string
     */
    public static function periodEnd(string $endedAt, ClinicalRequestDraftForm $form): string
    {
        return LocalDateTime::toUtc($endedAt, $form->endTime);
    }

    /**
     * Employee who issues the request as the only author of the activity.
     *
     * @param  string  $employeeUuid
     * @return list<ReferenceModel>
     */
    public static function authors(string $employeeUuid): array
    {
        return [ReferenceModel::employee($employeeUuid)];
    }

    /**
     * Kind of the activity being drafted.
     *
     * @param  string  $uuid
     * @param  CarePlanActivityDraftForm  $form
     * @return string
     */
    public static function draftKind(string $uuid, CarePlanActivityDraftForm $form): string
    {
        return $form->activityKind()->value;
    }

    /**
     * Text of an optional field, null when it is empty.
     *
     * @param  string  $text
     * @return string|null
     */
    public static function text(string $text): ?string
    {
        return $text === '' ? null : $text;
    }

    /**
     * Start of the first day of the draft, not earlier than the care plan starts.
     *
     * @param  string  $startedAt
     * @param  CarePlanActivityDraftForm  $form
     * @return string|null
     */
    public static function draftStart(string $startedAt, CarePlanActivityDraftForm $form): ?string
    {
        if ($startedAt === '') {
            return null;
        }

        $start = CarbonImmutable::parse(LocalDateTime::toUtc($startedAt, '00:00'));

        return $start->max($form->carePlanPeriod['start'] ?? $start)->toIso8601ZuluString();
    }

    /**
     * End of the last day of the draft, not later than the care plan ends.
     *
     * @param  string  $endedAt
     * @param  CarePlanActivityDraftForm  $form
     * @return string|null
     */
    public static function draftEnd(string $endedAt, CarePlanActivityDraftForm $form): ?string
    {
        if ($endedAt === '') {
            return null;
        }

        $end = CarbonImmutable::parse(LocalDateTime::toUtc($endedAt, '23:59:59'));

        return $end->min($form->carePlanPeriod['end'] ?? $end)->toIso8601ZuluString();
    }

    /**
     * Reference to the care plan the draft belongs to.
     *
     * @param  string  $carePlanUuid
     * @return ReferenceModel
     */
    public static function carePlanOfDraft(string $carePlanUuid): ReferenceModel
    {
        return ReferenceModel::resources([['uuid' => $carePlanUuid, 'type' => ResourceType::CARE_PLAN->value]])[0];
    }

    /**
     * Reference to the product the draft requests, null when it requests none by a reference.
     *
     * @param  string  $productId
     * @param  CarePlanActivityDraftForm  $form
     * @return ReferenceModel|null
     */
    public static function productOfDraft(string $productId, CarePlanActivityDraftForm $form): ?ReferenceModel
    {
        return $productId === '' || $form->requestedConcept() !== []
            ? null
            : ReferenceModel::resources([['uuid' => $productId, 'type' => $form->productType]])[0];
    }

    /**
     * Type of the product the draft requests, null when it requests a product of the catalog.
     *
     * @param  string  $uuid
     * @param  CarePlanActivityDraftForm  $form
     * @return CodeableConceptModel|null
     */
    public static function conceptOfDraft(string $uuid, CarePlanActivityDraftForm $form): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => array_filter([$form->requestedConcept()])]);
    }

    /**
     * Quantity of the draft in the units it is counted in, null when it is not set.
     *
     * @param  int|float|string|null  $quantity
     * @param  CarePlanActivityDraftForm  $form
     * @return QuantityModel|null
     */
    public static function quantityOfDraft(int|float|string|null $quantity, CarePlanActivityDraftForm $form): ?QuantityModel
    {
        return blank($quantity) ? null : QuantityModel::map([
            'value' => (float) $quantity,
            'system' => $form->quantitySystem,
            'code' => $form->quantityCode,
        ]);
    }

    /**
     * Daily amount of the draft in the units of its quantity, null when the draft has none.
     *
     * @param  string  $uuid
     * @param  CarePlanActivityDraftForm  $form
     * @return QuantityModel|null
     */
    public static function dailyAmountOfDraft(string $uuid, CarePlanActivityDraftForm $form): ?QuantityModel
    {
        return self::quantityOfDraft($form->plannedDailyAmount(), $form);
    }

    /**
     * Expected result of the activity as a list of codeable concepts, empty when it is not selected.
     *
     * @param  string  $goal
     * @return list<CodeableConceptModel>
     */
    public static function goals(string $goal): array
    {
        return CodeableConceptModel::mapMany([
            ['coding' => [['system' => CarePlanActivityDraftForm::GOAL_DICTIONARY, 'code' => $goal]]],
        ]);
    }
}
