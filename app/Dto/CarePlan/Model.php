<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\LocalDateTime;
use App\Enums\CarePlanStatus;
use App\Livewire\CarePlan\Forms\CarePlanForm;
use App\Models\CarePlan;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Care plan form or validated eHealth response mapped to model attributes, which are then mapped to the care plan model.
 * CarePlanDetails is used for mapping eHealth response data, CarePlanForm is used for mapping form data of a draft.
 * Properties without a mapping for the source keep their defaults, so a draft keeps the draft status.
 * Every property stored on the care plan has a #[Map] for the model, since Eloquent attributes are not declared properties
 * and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The concepts, the references and the period have none, since they are stored as related records.
 */
#[Map(source: CarePlanDetails::class)]
#[Map(source: CarePlanForm::class)]
#[Map(target: CarePlan::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'uuid', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public string $uuid;

    #[Map(source: '[status]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public string $status = CarePlanStatus::DRAFT->value;

    #[Map(source: '[requisition]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public ?string $requisition = null;

    #[Map(source: '[intent]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'intent', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public string $intent;

    #[Map(source: '[title]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'title', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public string $title;

    #[Map(source: 'context', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public ?string $context = null;

    #[Map(source: '[description]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'description', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public ?string $description = null;

    #[Map(source: '[note]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'note', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public ?string $note = null;

    #[Map(source: '[inform_with?][auth_method_id]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public ?string $informWith = null;

    /** @var list<array{coding: list<array{system: string, code: string}>, text?: string}> */
    #[Map(source: '[addresses]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'addresses', if: new SourceClass(CarePlanForm::class))]
    #[Map(if: new TargetClass(CarePlan::class))]
    public array $addresses = [];

    #[Map(source: '[category]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'category', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'category'])]
    public CodeableConceptModel $categoryConcept;

    #[Map(source: '[terms_of_service]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'termsOfService', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'termsOfService'])]
    public CodeableConceptModel $termsOfServiceConcept;

    #[Map(source: '[status_history]', if: new SourceClass(CarePlanDetails::class), transform: [self::class, 'statusReason'])]
    public ?CodeableConceptModel $statusReasonConcept = null;

    #[Map(source: '[author]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'authorUuid', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'employee'])]
    public ReferenceModel $authorReference;

    #[Map(source: '[subject]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'patientUuid', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'patient'])]
    public ReferenceModel $subjectReference;

    #[Map(source: '[encounter]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'encounter', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'encounter'])]
    public ReferenceModel $encounterIdentifier;

    #[Map(source: '[managing_organization]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'legalEntityUuid', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'legalEntity'])]
    public ReferenceModel $managingOrganization;

    #[Map(source: '[based_on]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $basedOn = null;

    #[Map(source: '[part_of]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $partOf = null;

    /** @var list<ReferenceModel> */
    #[Map(source: '[supporting_info]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'episodes', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'episodesOfCare'])]
    public array $supportingInfoReferences = [];

    /** @var list<ReferenceModel> */
    #[Map(source: '[contributor]', if: new SourceClass(CarePlanDetails::class), transform: [ReferenceModel::class, 'mapMany'])]
    #[Map(source: 'coAuthors', if: new SourceClass(CarePlanForm::class), transform: [ReferenceModel::class, 'employees'])]
    public array $contributors = [];

    #[Map(source: '[period][start]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'periodStart', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'periodStart'])]
    public string $periodStart;

    #[Map(source: '[period][end]', if: new SourceClass(CarePlanDetails::class))]
    #[Map(source: 'periodEnd', if: new SourceClass(CarePlanForm::class), transform: [self::class, 'periodEnd'])]
    public ?string $periodEnd = null;

    /**
     * Care plan category code from the form as a codeable concept of the care plan categories dictionary.
     *
     * @param  string  $category
     * @return CodeableConceptModel|null
     */
    public static function category(string $category): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'eHealth/care_plan_categories', 'code' => $category]]]);
    }

    /**
     * Terms of service code from the form as a codeable concept of the providing condition dictionary.
     *
     * @param  string  $termsOfService
     * @return CodeableConceptModel|null
     */
    public static function termsOfService(string $termsOfService): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(['coding' => [['system' => 'PROVIDING_CONDITION', 'code' => $termsOfService]]]);
    }

    /**
     * Reason of the latest status change the care plan has in its history, null when it was changed without a reason.
     *
     * @param  list<array{status: string, status_reason?: array|null, inserted_at: string}>|null  $statusHistory
     * @return CodeableConceptModel|null
     */
    public static function statusReason(?array $statusHistory): ?CodeableConceptModel
    {
        return CodeableConceptModel::map(collect($statusHistory)->sortBy('inserted_at')->last()['status_reason'] ?? null);
    }

    /**
     * Start date and time from the form as an ISO 8601 date-time in UTC.
     * The time is read from the form, since a transform receives the source along with the mapped value.
     *
     * @param  string  $periodStart
     * @param  CarePlanForm  $form
     * @return string
     */
    public static function periodStart(string $periodStart, CarePlanForm $form): string
    {
        return LocalDateTime::toUtc($periodStart, $form->periodStartTime);
    }

    /**
     * End of the end date from the form as an ISO 8601 date-time in UTC, null when no end is given.
     *
     * @param  string  $periodEnd
     * @return string|null
     */
    public static function periodEnd(string $periodEnd): ?string
    {
        return $periodEnd === '' ? null : LocalDateTime::toUtc($periodEnd, '23:59:59');
    }
}
