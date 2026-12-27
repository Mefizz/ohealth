<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\SubmittedToEHealth;
use App\Enums\CarePlanStatus;
use App\Enums\CarePlanTermsOfService;
use App\Enums\JobStatus;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Period;
use App\Models\Person\Person;
use Carbon\CarbonImmutable;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Str;
use App\Repositories\Repository;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;

class CarePlan extends Model implements SubmittedToEHealth
{
    use HasFactory;
    use HasCamelCasing;
    public const string RESOURCE_TYPE = 'care_plan';

    /**
     * Categories of rehabilitation care plans.
     */
    public const array REHABILITATION_CATEGORIES = ['class_23', 'class_24', 'class_25'];

    protected $fillable = [
        'uuid',
        'person_id',
        'author_id',
        'legal_entity_id',
        'status',
        'category',
        'context',
        'title',
        'period_start',
        'period_end',
        'terms_of_service',
        'encounter_id',
        'addresses',
        'description',
        'supporting_info',
        'note',
        'inform_with',
        'requisition',
        'category_id',
        'encounter_identifier_id',
        'care_manager_id',
        'author_reference_id',
        'managing_organization_id',
        'terms_of_service_concept_id',
        'intent',
        'status_reason_id',
        'subject_reference_id',
        'based_on_id',
        'part_of_id',

        'details_synced_at',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'addresses' => 'array',
        'supporting_info' => 'array',

        'details_synced_at' => 'datetime',
    ];

    public function displayTitle(): string
    {
        $title = trim((string) $this->title);
        if ($title !== '' && !Str::isUuid($title)) {
            return $title;
        }

        return filled($this->requisition)
            ? __('care-plan.care_plan_with_number', ['number' => $this->requisition])
            : __('care-plan.care_plan');
    }

    /**
     * Filter the care plans requests can be based on: active ones whose period has not ended.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function openForRequests(Builder $query): Builder
    {
        return $query->whereStatus(CarePlanStatus::ACTIVE->value)->notExpired();
    }

    /**
     * Filter the care plans new activities can be added to: signed, not finished and with all their details stored.
     * The first activity makes a new care plan active.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function openForActivities(Builder $query): Builder
    {
        return $query->whereIn('status', [CarePlanStatus::PENDING->value, CarePlanStatus::ACTIVE->value])
            ->whereNotNull('details_synced_at')
            ->notExpired();
    }

    /**
     * Filter the care plans whose period has not ended.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function notExpired(Builder $query): Builder
    {
        return $query->where(static fn (Builder $period): Builder => $period
            ->whereNull('period_end')
            ->orWhereDate('period_end', '>=', today()));
    }

    /**
     * Filter the care plans the user can read: the ones of the legal entity and the ones with an active approval,
     * for reading or for writing, granted to an employee of the user or to the legal entity.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function readableFor(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        if ($user->cannot('care_plan:read')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(static fn (Builder $readable): Builder => $readable
            ->whereLegalEntityId($legalEntity->id)
            ->orWhereIn('id', Approval::whereApprovableType(self::class)
                ->active()
                ->grantedToEmployeesOrLegalEntity($user, $legalEntity)
                ->select('approvable_id')));
    }

    /**
     * Filter the care plans the user can add activities to: the ones managed by the legal entity with an active approval
     * for writing granted to an employee of the user.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function writableFor(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        if ($user->cannot('care_plan:write')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereLegalEntityId($legalEntity->id)
            ->whereIn('id', Approval::whereApprovableType(self::class)
                ->active()
                ->whereAccessLevel('write')
                ->grantedToEmployees($user, $legalEntity)
                ->select('approvable_id'));
    }

    /**
     * Filter the signed care plans whose activities the user can add and close: the ones the user can write to and
     * the inpatient ones managed by the legal entity, which need no approval of the patient.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function activitiesManageableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        if ($user->cannot('care_plan:write') || Employee::forUserInLegalEntity($user, $legalEntity)->doesntExist()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereLegalEntityId($legalEntity->id)
            ->whereIn('status', [CarePlanStatus::PENDING->value, CarePlanStatus::ACTIVE->value])
            ->whereNotNull('details_synced_at')
            ->where(static fn (Builder $accessible): Builder => $accessible
                ->where(static fn (Builder $approved): Builder => $approved->writableFor($user, $legalEntity))
                ->orWhere(static fn (Builder $inpatient): Builder => $inpatient->inpatientOf($legalEntity)));
    }

    /**
     * Filter the inpatient care plans managed by the legal entity.
     *
     * @param  Builder  $query
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function inpatientOf(Builder $query, LegalEntity $legalEntity): Builder
    {
        return $query->whereLegalEntityId($legalEntity->id)
            ->whereRelation('termsOfServiceConcept.coding', 'code', CarePlanTermsOfService::INPATIENT->value)
            ->where(static fn (Builder $managed): Builder => $managed
                ->whereNull('managing_organization_id')
                ->orWhereRelation('managingOrganization', 'value', $legalEntity->uuid));
    }

    /**
     * Filter the care plans the user can cancel: the ones the user authored whose activities are all finished.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function cancellableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->closableBy($user, $legalEntity)
            ->whereHas('authorReference', static fn (Builder $author): Builder => $author->whereIn(
                'value',
                Employee::forUserInLegalEntity($user, $legalEntity)->pluck('uuid')
            ));
    }

    /**
     * Filter the care plans the user can complete: the ones whose activities are all finished, at least one of them
     * completed.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function completableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->closableBy($user, $legalEntity)
            ->whereRelation('activities', 'status', CarePlanActivity::STATUS_COMPLETED);
    }

    /**
     * Filter the signed care plans the user can write to that have neither unfinished activities nor a submission
     * eHealth is still processing.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function closableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->writableFor($user, $legalEntity)
            ->whereIn('status', [CarePlanStatus::PENDING->value, CarePlanStatus::ACTIVE->value])
            ->whereNotNull('details_synced_at')
            ->whereDoesntHave('activities', static fn (Builder $activity): Builder => $activity
                ->whereNotIn('status', CarePlanActivity::FINAL_STATUSES))
            ->whereDoesntHave('ehealthLinks', static fn (Builder $link): Builder => $link
                ->whereStatus(JobStatus::PENDING->value));
    }

    /**
     * Filter the signed care plans the user can request an approval for: the unfinished ones of the legal entity with
     * all their details stored and no submission eHealth is still processing.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function approvalRequestableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        if ($user->cannot('care_plan:write')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereLegalEntityId($legalEntity->id)
            ->whereNotNull('uuid')
            ->whereIn('status', [CarePlanStatus::PENDING->value, CarePlanStatus::ACTIVE->value, CarePlanStatus::ON_HOLD->value])
            ->whereNotNull('details_synced_at')
            ->whereDoesntHave('ehealthLinks', static fn (Builder $link): Builder => $link
                ->whereStatus(JobStatus::PENDING->value));
    }

    /**
     * Whether the legal entity manages the care plan.
     *
     * @param  LegalEntity  $legalEntity
     * @return bool
     */
    public function isManagedBy(LegalEntity $legalEntity): bool
    {
        $managingOrganizationUuid = $this->managingOrganization?->value;

        return filled($managingOrganizationUuid)
            ? $managingOrganizationUuid === $legalEntity->uuid
            : $this->legalEntityId === $legalEntity->id;
    }

    /**
     * Whether the care plan is an inpatient one managed by the legal entity. The patient does not confirm its approvals.
     *
     * @param  LegalEntity  $legalEntity
     * @return bool
     *
     * @see https://e-health-ua.atlassian.net/wiki/spaces/EH/pages/17629119758/RC._Create+Approval_EN
     */
    public function isInpatientOf(LegalEntity $legalEntity): bool
    {
        return $this->termsOfServiceCode() === CarePlanTermsOfService::INPATIENT->value && $this->isManagedBy($legalEntity);
    }

    public function requiresFhirImport(): bool
    {
        // Local conversion marker: legacy rows need a detail import before they can be edited or signed.
        return $this->detailsSyncedAt === null
            || ($this->relationLoaded('activities') && $this->activities->contains(
                static fn (CarePlanActivity $activity): bool => $activity->detailsSyncedAt === null
            ));
    }

    public function subjectReference(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'subject_reference_id');
    }

    public function statusReasonConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'status_reason_id');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'author_id');
    }

    public function legalEntity(): BelongsTo
    {
        return $this->belongsTo(LegalEntity::class);
    }

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }

    public function episodeUuid(): ?string
    {
        return Repository::carePlan()->episodeUuid($this);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(CarePlanActivity::class);
    }

    public function categoryConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'category_id');
    }

    public function authorReference(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'author_reference_id');
    }

    public function basedOn(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'based_on_id');
    }

    public function partOf(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'part_of_id');
    }

    public function managingOrganization(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'managing_organization_id');
    }

    public function termsOfServiceConcept(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'terms_of_service_concept_id');
    }

    public function contributors(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'care_plan_contributors')->withPivot('position')->orderByPivot('position');
    }

    public function encounterIdentifier(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'encounter_identifier_id');
    }

    public function careManager(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'care_manager_id');
    }

    public function supportingInfoReferences(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'care_plan_supporting_info');
    }

    public function effectivePeriod(): MorphOne
    {
        return $this->morphOne(Period::class, 'periodable');
    }

    public function approvals(): MorphMany
    {
        return $this->morphMany(Approval::class, 'approvable');
    }

    /**
     * Whether an active approval lets the employee write to the care plan.
     *
     * @param  string|null  $employeeUuid
     * @return bool
     */
    public function hasGrantedApprovalForEmployeeUuid(?string $employeeUuid): bool
    {
        return $this->loadMissing('approvals.grantedTo')->approvals->contains(
            static fn (Approval $approval): bool => $approval->grantedTo?->value === $employeeUuid
                && $approval->accessLevel === Approval::ACCESS_WRITE
                && $approval->expiresAt !== null
                && $approval->grantsAccess()
        );
    }

    /**
     * Start and end of the care plan in the application timezone.
     *
     * @return array{start: CarbonImmutable|null, end: CarbonImmutable|null}
     */
    public function localPeriod(): array
    {
        return array_map(
            static fn(?string $moment): ?CarbonImmutable => $moment === null
                ? null
                : CarbonImmutable::parse($moment, 'UTC')->setTimezone(config('app.timezone')),
            [
                'start' => $this->effectivePeriod?->getRawOriginal('start'),
                'end' => $this->effectivePeriod?->getRawOriginal('end'),
            ],
        );
    }

    /**
     * Codes and dictionaries of the diagnoses the care plan addresses.
     *
     * @return list<array{system: string, code: string}>
     */
    public function diagnosisCodings(): array
    {
        return array_merge(...array_column($this->addresses ?? [], 'coding'));
    }

    /**
     * Whether the care plan is for rehabilitation, which has its own rules for the grounds of the activities.
     *
     * @return bool
     */
    public function isRehabilitation(): bool
    {
        $category = str_replace(' ', '_', strtolower((string) $this->categoryConcept?->coding->first()?->code));

        return in_array($category, self::REHABILITATION_CATEGORIES, true);
    }

    public function termsOfServiceCode(): ?string
    {
        $code = $this->termsOfServiceConcept?->coding?->first()?->code;
        $legacy = $this->termsOfService;

        return $code ?? (is_array($legacy) ? data_get($legacy, 'coding.0.code') : $legacy);
    }

    public function ehealthLinks(): MorphMany
    {
        return $this->morphMany(EhealthLink::class, 'linkable');
    }

    public function getStatusDisplayAttribute(): string
    {
        // Simple translation check, fallback to english or original
        $statusStr = strtolower($this->status ?? 'new');
        $translated = __('care-plan.status.' . $statusStr);

        return $translated === 'care-plan.status.' . $statusStr ? ucfirst($statusStr) : $translated;
    }

    public function getEhealthIdAttribute(): ?string
    {
        return $this->uuid;
    }

    public function getEpisodeIdAttribute(): ?string
    {
        foreach ($this->supportingInfo['episodes'] ?? [] as $episode) {
            return $episode['uuid'] ?? $episode['id'] ?? null;
        }

        return $this->episodeUuid();
    }

    public function getNotesAttribute(): ?string
    {
        return $this->note;
    }

    public function getExtendedDescriptionAttribute(): ?string
    {
        return $this->description;
    }

    public function getAdditionalInfoAttribute(): ?string
    {
        return $this->context;
    }

    public function getCareProvisionConditionsAttribute(): ?string
    {
        return match ($this->termsOfService) {
            'OUTPATIENT' => __('care-plan.terms_outpatient'),
            'INPATIENT' => __('care-plan.terms_inpatient'),
            default => $this->termsOfService,
        };
    }

    public function getMedicalConditionAttribute(): ?string
    {
        if (!$this->relationLoaded('encounter') || $this->encounter === null) {
            return '—';
        }
        $condition = MedicalEventsRepository::encounter()
            ->primaryDiagnosisConditions($this->encounter)->first();
        $concept = $condition?->code;
        $coding = $concept?->coding->first();

        return trim(($coding?->code ?? '').' - '.($coding?->display ?? $concept?->text ?? ''), ' -') ?: '—';
    }

    public function getAuthorNameAttribute(): string
    {
        if ($this->relationLoaded('author')) {
            return $this->author?->party?->fullName ?? '—';
        }

        return '—';
    }
}
