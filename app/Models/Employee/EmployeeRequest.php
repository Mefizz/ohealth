<?php

declare(strict_types=1);

namespace App\Models\Employee;

use App\Models\User;
use App\Models\Revision;
use App\Casts\EHealthDateCast;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Enums\Status;
use App\Models\LegalEntity;
use App\Models\Relations\ScienceDegree;
use App\Models\Relations\Education;
use App\Models\Relations\Qualification;
use App\Models\Relations\Speciality;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Represents a request to create or modify an employee.
 * Inherits common properties from BaseEmployee.
 */
class EmployeeRequest extends BaseEmployee
{
    /**
     * Outcomes of the synchronization of one pending request with eHealth.
     */
    public const string SYNC_APPROVED = 'approved';
    public const string SYNC_REJECTED = 'rejected';
    public const string SYNC_EXPIRED = 'expired';
    public const string SYNC_PENDING = 'pending';
    public const string SYNC_FAILED = 'failed';
    public const string SYNC_EMPLOYEE_NOT_FOUND = 'employee_not_found';

    protected $table = 'employee_requests';

    /**
     * The attributes that are mass assignable.
     * Extends the list from the parent BaseEmployee class.
     */
    protected $fillable = [
        'uuid',
        'legal_entity_uuid',
        'division_uuid',
        'legal_entity_id',
        'status',
        'position',
        'start_date',
        'end_date',
        'party_id',
        'employee_type',
        'user_id',
        'division_id',
        'inserted_at',
        'applied_at',
        'employee_id',
        'email',
        'sync_status',
        'created_at'
    ];

    /**
     * The attributes that should be cast.
     * Extends the casts from the parent BaseEmployee class.
     */
    protected $casts = [
        'status' => RequestStatus::class,
        'start_date' => EHealthDateCast::class,
        'end_date' => EHealthDateCast::class,
        'applied_at' => 'datetime',
        'inserted_at' => 'datetime',
        'created_at' => 'datetime'
    ];

    // --- REQUEST-SPECIFIC RELATIONS ---

    /**
     * The employee this request is associated with (can be null for new employees).
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * The user this request is associated with (can be null for synced employees)
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function revision(): MorphOne
    {
        return $this->morphOne(Revision::class, 'revisionable');
    }

    public function scienceDegree(): MorphOne
    {
        return $this->morphOne(ScienceDegree::class, 'science_degreeable');
    }

    public function educations(): MorphMany
    {
        return $this->morphMany(Education::class, 'educationable');
    }

    public function qualifications(): MorphMany
    {
        return $this->morphMany(Qualification::class, 'qualificationable');
    }

    public function specialities(): MorphMany
    {
        return $this->morphMany(Speciality::class, 'specialityable');
    }

    /**
     * Local draft: saved only in MIS, not signed/sent to eHealth (no UUID).
     * Status stays NEW; applied_at is irrelevant — UUID is the source of truth.
     */
    public function isLocalDraft(): bool
    {
        return blank($this->uuid) && $this->status === RequestStatus::NEW;
    }

    /**
     * Submitted to eHealth, awaiting APPROVED/REJECTED/EXPIRED.
     * Includes legacy rows that still use local SIGNED status.
     * Do not gate on applied_at — details sync previously set it for still-NEW rows.
     */
    public function isPendingEhealth(): bool
    {
        if ($this->status === RequestStatus::SIGNED) {
            return true;
        }

        return $this->status === RequestStatus::NEW && filled($this->uuid);
    }

    /**
     * Compares the request start date with an eHealth start date by calendar day.
     *
     * @param  mixed  $remoteDate  Start date of the eHealth employee.
     * @return bool False when either date is empty or cannot be parsed.
     */
    public function startsOnSameDay(mixed $remoteDate): bool
    {
        $localDate = $this->startDate;

        if ($localDate === null || $localDate === '' || $remoteDate === null || $remoteDate === '') {
            return false;
        }

        try {
            return Carbon::parse($localDate)->isSameDay(Carbon::parse($remoteDate));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Compares the request division with the division of an eHealth employee.
     *
     * @param  array<string, mixed>  $employee  eHealth employee with a nested division or division_id.
     * @return bool
     */
    public function matchesRemoteDivision(array $employee): bool
    {
        return ($employee['division']['uuid'] ?? ($employee['division_id'] ?? null))
            === ($this->division?->uuid ?? $this->divisionUuid);
    }

    /**
     * Returns the tax ID of the party stored in the request revision.
     *
     * @return string|null
     */
    public function revisionTaxId(): ?string
    {
        return data_get($this->revision?->data, 'party.tax_id');
    }

    /**
     * Determines whether the eHealth employee of an approved request has to be searched before its content is applied.
     * The content of a request superseded by a newer applied one is not applied.
     *
     * @param  array  $remoteRequest  Validated eHealth employee request.
     * @return bool
     */
    public function needsEmployeeSearch(array $remoteRequest): bool
    {
        return blank($remoteRequest['employee_id'] ?? null)
            && $this->revision?->status !== RevisionStatus::OUTDATED;
    }

    /**
     * Builds the Get Employees filters for the approved employees of this request.
     *
     * @param  LegalEntity  $legalEntity  Legal entity of the request.
     * @return array<string, mixed>
     */
    public function approvedEmployeeFilters(LegalEntity $legalEntity): array
    {
        return array_filter([
            'tax_id' => $this->revisionTaxId(),
            'status' => Status::APPROVED->value,
            'legal_entity_id' => $legalEntity->uuid,
            'page_size' => 50,
            'division_id' => $this->division?->uuid ?? $this->divisionUuid,
            'employee_type' => $this->employeeType,
        ]);
    }

    /**
     * Selects the only eHealth employee matching the position, employee type, start date (same day when both are set)
     * and division of the request; a linked employee UUID replaces the division match.
     *
     * @param  list<array<string, mixed>>  $employeesList  Validated eHealth employees.
     * @return array<string, mixed>|null Null when there is no match or more than one match.
     */
    public function pickApprovedEmployee(array $employeesList): ?array
    {
        if ($employeesList === []) {
            Log::warning('[EmployeeRequest] No approved employees found in eHealth.', ['employee_request_id' => $this->id]);

            return null;
        }

        $employeeUuid = $this->employee?->uuid ?? data_get($this->revision?->data, 'employee_uuid');
        $matches = [];

        foreach ($employeesList as $remoteEmployee) {
            if (!isset($remoteEmployee['uuid'])) {
                Log::warning('[EmployeeRequest] Skipping remote employee record without uuid.');

                continue;
            }

            if (filled($employeeUuid) && $remoteEmployee['uuid'] !== $employeeUuid) {
                continue;
            }

            $positionMatch = ($remoteEmployee['position'] ?? '') === $this->position;
            $typeMatch = ($remoteEmployee['employee_type'] ?? '') === $this->employeeType;

            $dateMatch = true;
            if ($this->startDate && !empty($remoteEmployee['start_date'])) {
                $dateMatch = $this->startsOnSameDay($remoteEmployee['start_date']);
            }

            $divisionMatch = filled($employeeUuid) || $this->matchesRemoteDivision($remoteEmployee);

            if ($positionMatch && $typeMatch && $dateMatch && $divisionMatch) {
                $matches[] = $remoteEmployee;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Local draft: NEW without eHealth UUID (same rules as isLocalDraft()).
     *
     * @param  Builder<EmployeeRequest>  $query
     * @return Builder<EmployeeRequest>
     */
    public function scopeLocalDraft(Builder $query): Builder
    {
        return $query
            ->where('status', RequestStatus::NEW)
            ->whereNull('uuid');
    }

    /**
     * Pending eHealth decision: NEW with uuid, or legacy SIGNED.
     *
     * @param  Builder<EmployeeRequest>  $query
     * @return Builder<EmployeeRequest>
     */
    public function scopePendingEhealth(Builder $query): Builder
    {
        return $query->where(function (Builder $inner): void {
            $inner
                ->where('status', RequestStatus::SIGNED)
                ->orWhere(function (Builder $newSubmitted): void {
                    $newSubmitted
                        ->where('status', RequestStatus::NEW)
                        ->whereNotNull('uuid');
                });
        });
    }

    /**
     * Requests of the employee position sent to eHealth without a synchronized decision.
     * Requests superseded by a newer applied request are excluded.
     *
     * @param  Builder<EmployeeRequest>  $query
     * @param  Employee  $employee
     * @return Builder<EmployeeRequest>
     */
    public function scopeSentForEmployee(Builder $query, Employee $employee): Builder
    {
        return $query
            ->where('employee_id', $employee->id)
            ->where('legal_entity_id', $employee->legalEntityId)
            ->pendingEhealth()
            ->whereNotNull('uuid')
            ->whereRelation('revision', 'status', '!=', RevisionStatus::OUTDATED);
    }

    public function scopeSearchByRequestId(Builder $query, string $requestId): Builder
    {
        return $query->where(function (Builder $ids) use ($requestId): void {
            $ids->whereLike('uuid', addcslashes($requestId, '\\%_') . '%');

            if (ctype_digit($requestId) && (string) (int) $requestId === $requestId) {
                $ids->orWhere(function (Builder $local) use ($requestId): void {
                    $local->whereKey((int) $requestId)
                        ->whereRaw("NULLIF(CAST(uuid AS TEXT), '') IS NULL");
                });
            }
        });
    }

    /**
     * Search by full name words against linked party and/or revision.party JSON.
     * Each word must match at least one name part (same idea as EmployeeIndex).
     *
     * @param  Builder<EmployeeRequest>  $query
     * @return Builder<EmployeeRequest>
     */
    public function scopeSearchByFullName(Builder $query, string $search): Builder
    {
        $words = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return $query;
        }

        return $query->where(function (Builder $outer) use ($words): void {
            $outer
                ->whereHas('party', function (Builder $partyQuery) use ($words): void {
                    foreach ($words as $word) {
                        $term = '%' . $word . '%';
                        $partyQuery->where(function (Builder $nameQuery) use ($term): void {
                            $nameQuery
                                ->whereLike('last_name', $term)
                                ->orWhereLike('first_name', $term)
                                ->orWhereLike('second_name', $term);
                        });
                    }
                })
                ->orWhereHas('revision', function (Builder $revisionQuery) use ($words): void {
                    foreach ($words as $word) {
                        $term = '%' . $word . '%';
                        $revisionQuery->where(function (Builder $nameQuery) use ($term): void {
                            // JSON path is Postgres-specific; whereLike still abstracts case-insensitive matching.
                            $nameQuery
                                ->whereLike(DB::raw("(data->'party'->>'last_name')"), $term)
                                ->orWhereLike(DB::raw("(data->'party'->>'first_name')"), $term)
                                ->orWhereLike(DB::raw("(data->'party'->>'second_name')"), $term);
                        });
                    }
                });
        });
    }

    // --- TEMPORARY SCOPES (to be removed after controller refactoring) ---

    public function scopeEmployeeInstance(Builder $query, int $userId, string $legalEntityUUID, array $roles, bool $isInclude = false): void
    {
        $query->where('user_id', $userId)
            ->where('legal_entity_uuid', $legalEntityUUID)
            ->when(
                $isInclude,
                fn ($q) => $q->whereIn('employee_type', $roles),
                fn ($q) => $q->whereNotIn('employee_type', $roles)
            );
    }
}
