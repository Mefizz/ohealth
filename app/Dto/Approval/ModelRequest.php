<?php

declare(strict_types=1);

namespace App\Dto\Approval;

use App\Dto\Reference\Model as ReferenceModel;
use App\Enums\Person\ApprovalStatus;
use App\Livewire\CarePlan\Forms\CarePlanApprovalForm;
use App\Models\CarePlan;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Requested approval of a care plan mapped to model attributes, before eHealth has created it.
 * CarePlanApprovalForm is used for the access an employee requests, CarePlan for the access of its author.
 * The recipient has no mapping for the model, since it is stored as a related record.
 */
#[Map(source: CarePlanApprovalForm::class)]
#[Map(source: CarePlan::class)]
#[Map(target: Approval::class)]
class ModelRequest
{
    #[Map(source: 'employeeUuid', transform: [ReferenceModel::class, 'employee'], if: new SourceClass(CarePlanApprovalForm::class))]
    #[Map(source: '[authorReference]', transform: [self::class, 'author'], if: new SourceClass(CarePlan::class))]
    public ReferenceModel $grantedTo;

    #[Map(source: 'authMethodUuid', transform: [self::class, 'authorizeWith'], if: new SourceClass(CarePlanApprovalForm::class))]
    #[Map(if: new TargetClass(Approval::class))]
    public ?string $authorizeWith = null;

    #[Map(if: new TargetClass(Approval::class))]
    public string $accessLevel = Approval::ACCESS_WRITE;

    #[Map(if: new TargetClass(Approval::class))]
    public string $status = ApprovalStatus::PENDING->value;

    /**
     * Authentication method of the patient, null when the patient does not confirm the approval.
     *
     * @param  string  $authMethodUuid
     * @return string|null
     */
    public static function authorizeWith(string $authMethodUuid): ?string
    {
        return $authMethodUuid === '' ? null : $authMethodUuid;
    }

    /**
     * Reference to the author of the care plan.
     *
     * @param  Identifier  $author
     * @return ReferenceModel
     */
    public static function author(Identifier $author): ReferenceModel
    {
        return ReferenceModel::employee($author->value);
    }
}
