<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql;

use App\Contracts\SubmittedToEHealth;
use App\Enums\JobStatus;
use App\Enums\Person\AuthenticationMethod;
use App\Enums\Person\DeviceRequestStatus;
use App\Enums\User\Role;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\User;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

class DeviceRequestRequest extends Model implements SubmittedToEHealth
{
    use HasCamelCasing;

    public function __construct(array $attributes = [])
    {
        $this->mergeFillable(array_map(Str::camel(...), $this->getFillable()));
        parent::__construct($attributes);
    }

    protected $table = 'device_request_requests';

    protected $fillable = [
        'uuid',
        'employee_id',
        'person_id',
        'division_id',
        'status',
        'request_number',
        'started_at',
        'ended_at',
        'device_id',
        'quantity',
        'program_id',
        'intent_id',
        'category_id',
        'based_on_id',
        'context_id',
        'priority_id',
        'note',
        'supporting_info',
        'request_payload',
        'remote_details',
        'sms_resent_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'quantity' => 'decimal:2',
        'supporting_info' => 'array',
        'request_payload' => 'array',
        'remote_details' => 'array',
        'sms_resent_at' => 'datetime',
    ];

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function basedOn(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'based_on_id');
    }

    public function context(): BelongsTo
    {
        return $this->belongsTo(Identifier::class, 'context_id');
    }

    public function intent(): BelongsTo
    {
        return $this->belongsTo(Coding::class, 'intent_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'category_id');
    }

    public function priority(): BelongsTo
    {
        return $this->belongsTo(CodeableConcept::class, 'priority_id');
    }

    /**
     * {@inheritDoc}
     */
    public function ehealthLinks(): MorphMany
    {
        return $this->morphMany(EhealthLink::class, 'linkable');
    }

    /**
     * Whether the device request is a draft that can be changed, signed or deleted.
     *
     * @return bool
     */
    public function isEditableRequest(): bool
    {
        return DeviceRequestStatus::resolve($this->status) === DeviceRequestStatus::DRAFT
            && $this->requestPayload !== null
            && !$this->isSubmissionPending();
    }

    /**
     * Whether eHealth has not returned the result of the last submission yet.
     *
     * @return bool
     */
    public function isSubmissionPending(): bool
    {
        return $this->ehealthLinks()->whereStatus(JobStatus::PENDING->value)->exists();
    }

    /**
     * Activity of the care plan of the legal entity the device request is based on.
     *
     * @param  int  $legalEntityId
     * @return CarePlanActivity|null
     */
    public function carePlanActivity(int $legalEntityId): ?CarePlanActivity
    {
        return CarePlanActivity::whereUuid($this->basedOn?->value)
            ->whereHas('carePlan', fn (Builder $carePlan): Builder => $carePlan
                ->wherePersonId($this->personId)
                ->whereLegalEntityId($legalEntityId))
            ->with('carePlan.person')
            ->first();
    }

    /**
     * Message about the device request eHealth has created: how the patient gets its number and redemption code.
     *
     * @return string
     */
    public function creationMessage(): string
    {
        $isInformedBySms = in_array(
            data_get($this->requestPayload, 'data.auth_type'),
            [AuthenticationMethod::OTP->value, AuthenticationMethod::THIRD_PERSON->value],
            true,
        );
        $key = ($this->programId === null ? 'created_' : 'created_program_') . ($isInformedBySms ? 'otp' : 'offline');

        return __('device-requests.messages.created_prefix', ['requisition' => (string) $this->requestNumber])
            . __('device-requests.messages.' . $key);
    }

    /**
     * Filter device requests of the patient.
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
     * Filter device requests issued in the encounter.
     *
     * @param  Builder  $query
     * @param  string  $encounterUuid
     * @return Builder
     */
    #[Scope]
    protected function issuedInEncounter(Builder $query, string $encounterUuid): Builder
    {
        return $query->whereHas('context', static fn (Builder $identifier): Builder => $identifier->whereValue($encounterUuid));
    }

    /**
     * Filter device requests issued by employees of the legal entity.
     *
     * @param  Builder  $query
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function issuedByLegalEntity(Builder $query, LegalEntity $legalEntity): Builder
    {
        return $query->whereHas('employee', static fn (Builder $employee): Builder => $employee->whereLegalEntityId($legalEntity->id));
    }

    /**
     * Filter drafts of device requests the user has prepared as a doctor or a specialist of the legal entity.
     *
     * @param  Builder  $query
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function draftedBy(Builder $query, User $user, LegalEntity $legalEntity): Builder
    {
        return $query->whereStatus(DeviceRequestStatus::DRAFT->value)
            ->whereNotNull('request_payload')
            ->whereHas('employee', static fn (Builder $employee): Builder => $employee
                ->forUserInLegalEntity($user, $legalEntity)
                ->whereIn('employee_type', [Role::DOCTOR->value, Role::SPECIALIST->value]));
    }

    /**
     * Filter device requests issued under an activity of a care plan of the patient one of the user's employees has an
     * active read approval on.
     *
     * ABAC rule 14.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @param  User  $user
     * @param  LegalEntity  $legalEntity
     * @return Builder
     */
    #[Scope]
    protected function basedOnApprovedCarePlan(
        Builder $query,
        Person|Preperson $patient,
        User $user,
        LegalEntity $legalEntity
    ): Builder {
        if ($patient instanceof Preperson) {
            return $query->whereRaw('1 = 0');
        }

        $activityIds = CarePlanActivity::whereIn(
            'care_plan_id',
            CarePlan::wherePersonId($patient->id)
                ->whereKey(Approval::carePlanAccessGrantedTo($user, $legalEntity)->pluck('approvable_id'))
                ->select('id')
        )
            ->pluck('uuid');

        return $query->whereHas(
            'basedOn',
            static fn (Builder $identifier): Builder => $identifier->whereIn('value', $activityIds)
        );
    }

    /**
     * Filter device requests issued under an activity of a care plan of the patient managed by the current legal entity.
     *
     * ABAC rule 17.
     *
     * @param  Builder  $query
     * @param  Person|Preperson  $patient
     * @return Builder
     */
    #[Scope]
    protected function basedOnCarePlanOfLegalEntity(Builder $query, Person|Preperson $patient): Builder
    {
        if ($patient instanceof Preperson) {
            return $query->whereRaw('1 = 0');
        }

        $activityIds = CarePlanActivity::whereIn(
            'care_plan_id',
            CarePlan::wherePersonId($patient->id)
                ->whereHas(
                    'managingOrganization',
                    static fn (Builder $identifier): Builder => $identifier->whereValue(legalEntity()->uuid)
                )
                ->select('id')
        )
            ->pluck('uuid');

        return $query->whereHas(
            'basedOn',
            static fn (Builder $identifier): Builder => $identifier->whereIn('value', $activityIds)
        );
    }
}
