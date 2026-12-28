<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\SubmittedToEHealth;
use App\Enums\CarePlanActivityKind;
use App\Enums\CarePlanStatus;
use App\Enums\JobStatus;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\MedicalEvents\Sql\Period;
use App\Models\MedicalEvents\Sql\Quantity;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Carbon\CarbonImmutable;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\DB;

class CarePlanActivity extends Model implements SubmittedToEHealth
{
    use HasFactory;
    use HasCamelCasing;

    /**
     * Status of a signed activity no request has been created for.
     */
    public const string STATUS_SCHEDULED = 'scheduled';

    /**
     * Status of an activity some request has been created for.
     */
    public const string STATUS_IN_PROGRESS = 'in-progress';

    /**
     * Status of an activity finished with a result.
     */
    public const string STATUS_COMPLETED = 'completed';

    /**
     * Status of an activity cancelled without a result.
     */
    public const string STATUS_CANCELLED = 'cancelled';

    /**
     * Statuses of a signed activity still carried out, in all the spellings they are stored with.
     */
    public const array OPEN_STATUSES = [self::STATUS_SCHEDULED, self::STATUS_IN_PROGRESS, 'in_progress'];

    /**
     * Statuses of a finished activity, in all the spellings they are stored with.
     */
    public const array FINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        'canceled',
        'entered-in-error',
        'entered_in_error',
    ];

    /**
     * Statuses of the requests that no longer keep their activity open, in all the spellings they are stored with.
     */
    public const array CLOSED_REQUEST_STATUSES = [
        'completed',
        'cancelled',
        'canceled',
        'rejected',
        'expired',
        'entered-in-error',
        'entered_in_error',
        'recalled',
        'revoked',
        'stopped',
    ];

    /**
     * Relations that hold the details of the activity.
     */
    public const array DETAIL_RELATIONS = [
        'carePlanReference.type.coding',
        'authorReferences.type.coding',
        'productConcept.coding',
        'statusReasonConcept.coding',
        'productReferenceIdentifier.type.coding',
        'locationIdentifier.type.coding',
        'performerIdentifier.type.coding',
        'programIdentifier.type.coding',
        'quantityQuantity',
        'dailyAmountQuantity',
        'remainingQuantityQuantity',
        'scheduledPeriod',
        'reasonConcepts.coding',
        'goalConcepts.coding',
        'outcomeConcepts.coding',
        'reasonReferences.type.coding',
        'outcomeReferences.type.coding',
    ];

    protected $fillable = [
        'uuid',
        'care_plan_id',
        'author_id',
        'status',
        'do_not_perform',
        'kind',
        'product_reference',
        'product_codeable_concept',
        'quantity',
        'quantity_system',
        'quantity_code',
        'daily_amount',
        'daily_amount_system',
        'daily_amount_code',
        'remaining_quantity',
        'remaining_quantity_system',
        'remaining_quantity_code',
        'reason_code',
        'reason_reference',
        'goal',
        'description',
        'program',
        'scheduled_period_start',
        'scheduled_period_end',
        'status_reason',
        'outcome_reference',
        'outcome_codeable_concept',
        'kind_id',
        'product_codeable_concept_id',
        'reason_code_id',
        'outcome_codeable_concept_id',
        'product_reference_id',
        'quantity_id',
        'daily_amount_id',
        'remaining_quantity_id',
        'remaining_quantity_type',
        'location_identifier_id',
        'performer_identifier_id',
        'program_identifier_id',
        'status_reason_concept_id',
        'scheduled_timing',
        'scheduled_string',

        'details_synced_at',
        'care_plan_reference_id',
    ];

    protected $casts = [
        'do_not_perform' => 'boolean',
        'quantity' => 'float',
        'daily_amount' => 'float',
        'remaining_quantity' => 'float',
        'reason_reference' => 'array',
        'goal' => 'array',
        'scheduled_period_start' => 'date',
        'scheduled_period_end' => 'date',
        'scheduled_timing' => 'array',

        'details_synced_at' => 'datetime',
    ];

    /**
     * Filter the signed activities the user can cancel or complete: the ones of the care plans the user manages
     * activities of, not finished and without a submission eHealth is still processing.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function closableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES)
            ->whereIn('care_plan_id', CarePlan::activitiesManageableBy($user, $legalEntity)->select('id'))
            ->whereDoesntHave('ehealthLinks', static fn (Builder $link): Builder => $link
                ->whereStatus(JobStatus::PENDING->value));
    }

    /**
     * Filter the unsigned drafts the user can change: the ones of the care plans the user manages activities of,
     * without a submission eHealth is still processing.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function draftFor(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->whereStatus(CarePlanStatus::DRAFT->value)
            ->whereIn('care_plan_id', CarePlan::activitiesManageableBy($user, $legalEntity)->select('id'))
            ->whereDoesntHave('ehealthLinks', static fn(Builder $link): Builder => $link
                ->whereStatus(JobStatus::PENDING->value));
    }

    public function quantityQuantity(): BelongsTo
    {
        return $this->belongsTo(Quantity::class, 'quantity_id');
    }

    public function remainingQuantityQuantity(): BelongsTo
    {
        return $this->belongsTo(Quantity::class, 'remaining_quantity_id');
    }

    public function locationIdentifier(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'location_identifier_id');
    }

    public function performerIdentifier(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'performer_identifier_id');
    }

    public function programIdentifier(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'program_identifier_id');
    }

    public function statusReasonConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'status_reason_concept_id');
    }

    public function authorReferences(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'care_plan_activity_authors', 'activity_id', 'identifier_id')->withPivot('position')->orderByPivot('position');
    }

    public function reasonConcepts(): BelongsToMany
    {
        return $this->belongsToMany(CodeableConcept::class, 'care_plan_activity_reason_codes', 'activity_id', 'concept_id')->withPivot('position')->orderByPivot('position');
    }

    public function goalConcepts(): BelongsToMany
    {
        return $this->belongsToMany(CodeableConcept::class, 'care_plan_activity_goal_concepts', 'activity_id', 'concept_id')->withPivot('position')->orderByPivot('position');
    }

    public function outcomeConcepts(): BelongsToMany
    {
        return $this->belongsToMany(CodeableConcept::class, 'care_plan_activity_outcome_concepts', 'activity_id', 'concept_id')->withPivot('position')->orderByPivot('position');
    }

    public function dailyAmountQuantity(): BelongsTo
    {
        return $this->belongsTo(Quantity::class, 'daily_amount_id');
    }

    public function scheduledPeriod(): MorphOne
    {
        return $this->morphOne(Period::class, 'periodable');
    }

    public function carePlanReference(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'care_plan_reference_id');
    }

    public function carePlan(): BelongsTo
    {
        return $this->belongsTo(CarePlan::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'author_id');
    }

    public function kindConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'kind_id');
    }

    public function productConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'product_codeable_concept_id');
    }

    public function reasonConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'reason_code_id');
    }

    public function outcomeConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'outcome_codeable_concept_id');
    }

    public function productReferenceIdentifier(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'product_reference_id');
    }

    public function reasonReferences(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'care_plan_activity_reasons', 'activity_id', 'identifier_id');
    }

    public function goalReferences(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'care_plan_activity_goals', 'activity_id', 'identifier_id');
    }

    public function outcomeReferences(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'care_plan_activity_outcomes', 'activity_id', 'identifier_id');
    }

    /**
     * Canonical activity kind used for UI and business rules.
     * The `kind` column is the source of truth; kindConcept may be stale after manual edits.
     */
    public function resolvedKind(): string
    {
        $kind = strtolower(trim((string) ($this->kind ?? '')));

        if ($kind !== '') {
            return match ($kind) {
                'servicerequest' => 'service_request',
                'medicationrequest' => 'medication_request',
                'devicerequest' => 'device_request',
                default => $kind,
            };
        }

        $this->loadMissing('kindConcept.coding');
        $conceptCode = strtolower(trim((string) ($this->kindConcept?->coding?->first()?->code ?? '')));

        return match ($conceptCode) {
            'servicerequest', 'service_request' => 'service_request',
            'medicationrequest', 'medication_request' => 'medication_request',
            'devicerequest', 'device_request' => 'device_request',
            default => $conceptCode,
        };
    }

    /**
     * UUID of the requested service, medication or device. It is kept as a reference; the column holds it only
     * in the activities stored before the references.
     *
     * @return string|null
     */
    public function productUuid(): ?string
    {
        return $this->productReferenceIdentifier?->value ?? $this->productReference;
    }

    /**
     * UUID of the medical program the activity is paid under, null when it has none. It is kept as a reference; the
     * column holds it only in the activities stored before the references.
     *
     * @return string|null
     */
    public function programUuid(): ?string
    {
        return $this->programIdentifier?->value ?? $this->program;
    }

    /**
     * Quantity the activity sets, null when it sets none. It is kept as a related record; the column holds it only
     * in the activities stored before those records.
     *
     * @return float|null
     */
    public function plannedQuantity(): ?float
    {
        return $this->quantityQuantity?->value ?? $this->quantity;
    }

    /**
     * Start and end of the activity in the application timezone, null when it is scheduled in another way. The period
     * is kept as a related record; the columns hold it only in the activities stored before those records.
     *
     * @return array{start: CarbonImmutable|null, end: CarbonImmutable|null}
     */
    public function localPeriod(): array
    {
        return $this->scheduledPeriod?->toLocal()
            ?? ['start' => $this->scheduledPeriodStart?->toImmutable(), 'end' => $this->scheduledPeriodEnd?->toImmutable()];
    }

    /**
     * Whether the activity is not signed yet.
     *
     * @return bool
     */
    public function isDraft(): bool
    {
        return $this->status === CarePlanStatus::DRAFT->value;
    }

    /**
     * Whether the activity is signed in eHealth and still carried out, so that requests can be based on it.
     * Activities received from eHealth keep its spelling of the status in progress.
     *
     * @return bool
     */
    public function isOpenForRequests(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    /**
     * Whether the draft has everything eHealth requires of an activity: an author, one requested product, either
     * a resource or a type of a device, and a whole number of devices.
     *
     * @return bool
     */
    public function isComplete(): bool
    {
        return $this->authorReferences->isNotEmpty()
            && ($this->productReferenceIdentifier === null) !== ($this->productConcept === null)
            && ($this->resolvedKind() !== CarePlanActivityKind::DEVICE_REQUEST->value
                || fmod($this->quantityQuantity?->value ?? 0.0, 1.0) === 0.0);
    }

    /**
     * Whether some prescription, service request or device request is based on the activity.
     *
     * @return bool
     */
    public function hasRequests(): bool
    {
        return $this->requests()->exists();
    }

    /**
     * Whether a prescription, a service request or a device request based on the activity is not finished yet.
     *
     * @return bool
     */
    public function hasOpenRequests(): bool
    {
        return $this->requests()
            ->whereNotIn(DB::raw('lower(status)'), self::CLOSED_REQUEST_STATUSES)
            ->exists();
    }

    /**
     * Requests of the kind of the activity based on it.
     *
     * @return Builder<MedicationRequestRequest>|Builder<DeviceRequestRequest>|Builder<ServiceRequestRequest>
     */
    public function requests(): Builder
    {
        $requests = match ($this->resolvedKind()) {
            CarePlanActivityKind::MEDICATION_REQUEST->value => MedicationRequestRequest::query(),
            CarePlanActivityKind::DEVICE_REQUEST->value => DeviceRequestRequest::query(),
            default => ServiceRequestRequest::query(),
        };

        return $requests->whereRelation('basedOn', 'value', $this->uuid);
    }

    /**
     * Mark the scheduled activity as in progress once a request based on it is created in eHealth.
     *
     * @return void
     */
    public function markInProgress(): void
    {
        if ($this->status === self::STATUS_SCHEDULED) {
            $this->update(['status' => self::STATUS_IN_PROGRESS]);
        }
    }

    public function ehealthLinks(): MorphMany
    {
        return $this->morphMany(EhealthLink::class, 'linkable');
    }
}
