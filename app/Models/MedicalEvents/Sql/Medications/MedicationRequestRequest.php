<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql\Medications;

use App\Enums\Medication\RequestResourceType;
use App\Enums\Medication\RequestSource;
use App\Enums\Person\MedicationRequestStatus;
use App\Models\CarePlanActivity;
use App\Models\User;
use App\Models\CarePlan;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Period;
use App\Models\Person\Person;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class MedicationRequestRequest extends Model
{
    use HasCamelCasing;

    protected $table = 'medication_request_requests';

    public const SOURCE_LOCAL = RequestSource::LOCAL->value;

    public const SOURCE_EHEALTH = RequestSource::EHEALTH->value;

    public const TYPE_REQUEST = RequestResourceType::REQUEST->value;

    public const TYPE_PRESCRIPTION = RequestResourceType::PRESCRIPTION->value;

    protected $attributes = [
        'source' => self::SOURCE_LOCAL,
        'resource_type' => self::TYPE_REQUEST,
    ];

    /**
     * Add real attributes you allow for mass assignment.
     */
    protected $fillable = [
        'uuid',
        'employee_id',
        'person_id',
        'division_id',
        'status',
        'request_number',
        'started_at',
        'ended_at',
        'medication_id',
        'medication_qty',
        'medication_program_id',
        'intent_id',
        'category_id',
        'based_on_id',
        'context_id',
        'priority_id',
        'prior_prescription_id',
        'container_dosage',
        'note',
        'inform_with',
        'ehealth_payload',
        'source',
        'resource_type',
        'details_synced_at',
        'signed_prescription_pending',
        'authored_on',
        'dispense_valid_from',
        'dispense_valid_to',
        'rejected_at',
        'rejected_by_uuid',
        'blocked_to',
        'reject_reason',
        'reject_reason_code',
        'block_reason',
        'block_reason_code',
        'quantity_id',
        'container_quantity_id',

    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'medication_qty' => 'decimal:10',
        'details_synced_at' => 'datetime',
        'signed_prescription_pending' => 'boolean',

        'ehealth_payload' => 'array',
    ];

    public function quantityQuantity(): BelongsTo
    {
        return $this->belongsTo(\App\Models\MedicalEvents\Sql\Quantity::class, 'quantity_id');
    }

    public function containerQuantity(): BelongsTo
    {
        return $this->belongsTo(\App\Models\MedicalEvents\Sql\Quantity::class, 'container_quantity_id');
    }

    public function references(): BelongsToMany
    {
        return $this->belongsToMany(Identifier::class, 'medication_request_references', 'medication_request_id', 'identifier_id')
            ->withPivot(['field', 'position'])->orderByPivot('position');
    }

    public function period(): MorphOne
    {
        return $this->morphOne(Period::class, 'periodable');
    }

    public function dosageInstructions(): HasMany
    {
        return $this->hasMany(DosageInstruction::class);
    }

    public function intent(): BelongsTo
    {
        return $this->belongsTo(Coding::class, 'intent_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'category_id');
    }

    public function basedOn(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'based_on_id');
    }

    public function context(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'context_id');
    }

    public function priority(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'priority_id');
    }

    /**
     * Employee who issues the request.
     *
     * @return BelongsTo
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * Patient the medication is prescribed to.
     *
     * @return BelongsTo
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * Filter the records of the patient.
     *
     * @param  Builder  $query
     * @param  int  $personId
     * @return Builder
     */
    #[Scope]
    protected function forPerson(Builder $query, int $personId): Builder
    {
        return $query->wherePersonId($personId);
    }

    /**
     * Filter the requests to issue a prescription, leaving out the issued prescriptions.
     *
     * @param  Builder  $query
     * @return Builder
     */
    #[Scope]
    protected function onlyRequests(Builder $query): Builder
    {
        return $query->whereResourceType(self::TYPE_REQUEST);
    }

    /**
     * Filter the records issued in the encounter.
     *
     * @param  Builder  $query
     * @param  string  $encounterUuid
     * @return Builder
     */
    #[Scope]
    protected function issuedInEncounter(Builder $query, string $encounterUuid): Builder
    {
        return $query->whereHas('context', static fn(Builder $identifier): Builder => $identifier->whereValue($encounterUuid));
    }

    /**
     * Filter the records issued by the employees of the legal entity.
     *
     * @param  Builder  $query
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function issuedByLegalEntity(Builder $query, LegalEntity $legalEntity): Builder
    {
        return $query->whereHas('employee', static fn(Builder $employee): Builder => $employee->whereLegalEntityId($legalEntity->id));
    }

    /**
     * Filter the records the user can reject: the ones issued by the legal entity and the ones based on the activities
     * of the care plans the user can change.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function manageableBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->where(static fn(Builder $manageable): Builder => $manageable
            ->issuedByLegalEntity($legalEntity)
            ->orWhereHas('basedOn', static fn(Builder $identifier): Builder => $identifier->whereIn(
                'value',
                CarePlanActivity::whereIn('care_plan_id', CarePlan::writableFor($user, $legalEntity)->select('id'))->selectRaw('uuid::text'),
            )));
    }

    /**
     * Whether eHealth does not inform patients about prescriptions of the medical program.
     *
     * @return bool
     */
    public function isNotificationDisabled(): bool
    {
        return (bool) data_get(
            dictionary()->medicalPrograms()->firstWhere('id', $this->medicationProgramId),
            'medical_program_settings.request_notification_disabled',
            false,
        );
    }

    /**
     * Whether the request is a local draft eHealth does not have yet.
     *
     * @return bool
     */
    public function isDraft(): bool
    {
        return $this->resourceType === self::TYPE_REQUEST
            && MedicationRequestStatus::resolve($this->status) === MedicationRequestStatus::DRAFT;
    }

    /**
     * Whether eHealth has the request and waits for it to be signed.
     *
     * @return bool
     */
    public function isAwaitingSignature(): bool
    {
        return $this->resourceType === self::TYPE_REQUEST
            && MedicationRequestStatus::resolve($this->status) === MedicationRequestStatus::NEW;
    }

    /**
     * UUID of the prescription eHealth created once the request was signed, null when it is not signed.
     *
     * @return string|null
     */
    public function prescriptionUuid(): ?string
    {
        return $this->resourceType === self::TYPE_PRESCRIPTION ? $this->uuid : ($this->ehealthPayload['active_id'] ?? null);
    }

    /**
     * Care plan activity of the legal entity the record is based on.
     *
     * @param  int  $legalEntityId
     * @return CarePlanActivity|null
     */
    public function carePlanActivity(int $legalEntityId): ?CarePlanActivity
    {
        return CarePlanActivity::whereUuid($this->basedOn?->value)
            ->whereHas('carePlan', fn(Builder $carePlan): Builder => $carePlan
                ->wherePersonId($this->personId)
                ->whereLegalEntityId($legalEntityId))
            ->with('carePlan.person')
            ->first();
    }
}
