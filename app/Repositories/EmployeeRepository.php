<?php

declare(strict_types=1);

namespace App\Repositories;

use Log;
use Throwable;
use RuntimeException;
use UnexpectedValueException;
use App\Core\Arr;
use App\Classes\eHealth\EHealth;
use App\Dto\Employee\Model as EmployeeData;
use App\Dto\Employee\Professional\Model as ProfessionalData;
use App\Dto\Party\Model as PartyData;
use App\Contracts\Dto\Model as ModelContract;
use App\Enums\JobStatus;
use App\Enums\Status;
use App\Models\Role;
use App\Models\Division;
use App\Models\LegalEntity;
use App\Models\User;
use App\Models\Relations\Party;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Approval;
use App\Exceptions\MedicalEvents\ApprovalVerificationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Enums\Employee\RequestStatus;
use App\Enums\Employee\RevisionStatus;
use App\Models\Employee\EmployeeRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Spatie\Permission\Guard;

readonly class EmployeeRepository
{
    public function hasPartyInLegalEntity(int $partyId, int $legalEntityId): bool
    {
        return Employee::wherePartyId($partyId)->whereLegalEntityId($legalEntityId)->exists();
    }

    public function requestMatchesEmployee(EmployeeRequest $request, Employee $employee): bool
    {
        if ((int) $request->legalEntityId !== (int) $employee->legalEntityId
            || ($request->employeeId !== null && (int) $request->employeeId !== (int) $employee->id)
            || ($request->partyId !== null && (int) $request->partyId !== (int) $employee->partyId)) {
            return false;
        }

        $employeeUuid = data_get($request->revision?->data, 'employee_uuid');
        if (filled($employeeUuid) && $employeeUuid !== $employee->uuid) {
            return false;
        }

        // Position and type are editable values, not identity, once the Employee is known.
        if ($request->employeeId !== null || filled($employeeUuid)) {
            return true;
        }

        $revisionEmployeeType = data_get($request->revision?->data, 'employee_request_data.employee_type');
        $revisionPosition = data_get($request->revision?->data, 'employee_request_data.position');
        if ((filled($request->employeeType) && $request->employeeType !== $employee->employeeType)
            || (filled($request->position) && $request->position !== $employee->position)
            || (filled($revisionEmployeeType) && $revisionEmployeeType !== $employee->employeeType)
            || (filled($revisionPosition) && $revisionPosition !== $employee->position)) {
            return false;
        }

        if ($request->partyId !== null) {
            return true;
        }

        $party = $employee->party;
        $partyUuid = data_get($request->revision?->data, 'party.uuid');
        $taxId = data_get($request->revision?->data, 'party.tax_id');

        return $party && ((filled($partyUuid) && $partyUuid === $party->uuid)
            || (filled($taxId) && $taxId === $party->taxId));
    }

    public function employeeForRequest(EmployeeRequest $request): ?Employee
    {
        $employee = $request->employee;

        return $employee && $this->requestMatchesEmployee($request, $employee) ? $employee : null;
    }

    public function latestDraftForEmployee(Employee $employee): ?EmployeeRequest
    {
        return EmployeeRequest::whereEmployeeId($employee->id)
            ->whereLegalEntityId($employee->legalEntityId)
            ->whereNull('uuid')
            ->whereNull('applied_at')
            ->with('revision')
            ->latest()
            ->latest('id')
            ->get()
            ->first(fn (EmployeeRequest $request): bool => $this->requestMatchesEmployee($request, $employee));
    }

    /**
     * Find the newest request of the position that was sent to eHealth and has no synchronized decision.
     * Requests superseded by a newer applied request are skipped.
     *
     * @param  Employee  $employee
     * @return EmployeeRequest|null
     */
    public function latestSentRequestForEmployee(Employee $employee): ?EmployeeRequest
    {
        return EmployeeRequest::sentForEmployee($employee)
            ->with('revision')
            ->latest()
            ->latest('id')
            ->get()
            ->first(fn (EmployeeRequest $request): bool => $this->requestMatchesEmployee($request, $employee));
    }

    /**
     * Links the position to its approved requests imported before it was stored: their revision keeps the employee UUID
     * returned by Get Employee ID by Employee Request ID.
     *
     * @param  Employee  $employee  Stored position with its party.
     * @return void
     */
    public function linkImportedRequests(Employee $employee): void
    {
        EmployeeRequest::whereLegalEntityId($employee->legalEntityId)
            ->whereNull('employee_id')
            ->where('status', RequestStatus::APPROVED)
            ->whereRelation('revision', 'data->employee_uuid', $employee->uuid)
            ->update([
                'employee_id' => $employee->id,
                'party_id' => $employee->partyId,
                'sync_status' => JobStatus::COMPLETED->value,
            ]);
    }

    /**
     * Finds the request of the position by its type, position, division and start date: a linked request,
     * then the only unlinked one. For a position without an account the latest approved linked request is returned
     * before the unlinked one even when these values have changed since the request.
     *
     * @param  Employee  $employee
     * @param  string|null  $divisionUuid
     * @param  string|null  $startDate
     * @return EmployeeRequest|null
     */
    public function requestForEmployeeDetails(Employee $employee, ?string $divisionUuid, ?string $startDate): ?EmployeeRequest
    {
        $requests = EmployeeRequest::whereLegalEntityId($employee->legalEntityId)
            ->whereEmployeeType($employee->employeeType)
            ->wherePosition($employee->position)
            ->whereNotNull('uuid')
            ->where(fn (Builder $query) => $query->whereEmployeeId($employee->id)->orWhereNull('employee_id'))
            ->where(fn (Builder $query) => $query->wherePartyId($employee->partyId)->orWhereNull('party_id'))
            ->where('division_uuid', $divisionUuid)
            ->where('start_date', $startDate)
            ->with('revision')
            ->latest('applied_at')
            ->latest('id')
            ->get()
            ->filter(fn (EmployeeRequest $request): bool => $this->requestMatchesEmployee($request, $employee));

        $linked = $requests->first(fn (EmployeeRequest $request): bool => (int) $request->employeeId === (int) $employee->id);

        if ($linked === null && $employee->userId === null) {
            $linked = $employee->employeeRequests()
                ->where('status', RequestStatus::APPROVED)
                ->latest('applied_at')
                ->latest('id')
                ->first();
        }

        return $linked ?? ($requests->count() === 1 ? $requests->first() : null);
    }

    /** @return list<array<string, mixed>> */
    public function originalSpecialities(Employee|EmployeeRequest|null $source, ?int $legalEntityId, string $employeeType): array
    {
        $employee = $source instanceof EmployeeRequest ? $this->employeeForRequest($source) : $source;

        if (!$employee
            || !$employee->exists
            || (int) $employee->legalEntityId !== $legalEntityId
            || $employee->employeeType !== $employeeType
            || $employee->status !== Status::APPROVED) {
            return [];
        }

        $employee->loadMissing('specialities');

        return Arr::toCamelCase($employee->specialities->toArray());
    }

    public function activeForLegalEntity(User $user, LegalEntity $legalEntity, array $employeeTypes, ?string $employeeUuid = null): ?Employee
    {
        return Employee::forUserInLegalEntity($user, $legalEntity)->whereIn('employee_type', $employeeTypes)
            ->when($employeeUuid !== null, fn (Builder $query) => $query->whereUuid($employeeUuid))
            ->orderBy('id')->first();
    }

    /**
     * Select an active employee linked to the user in the given legal entity for approval creation.
     *
     * Requires an eHealth UUID and an available login role granting `approval:create`,
     * as checked by the `createForEmployee` policy. Prefers DOCTOR, then SPECIALIST,
     * then other eligible types; employees of the same priority are ordered by ID.
     *
     * @param  User  $user  The user whose linked employees are searched.
     * @param  LegalEntity  $legalEntity  The legal entity in which the approval is created.
     * @return Employee The first eligible employee.
     * @throws ApprovalVerificationException If no eligible employee is found.
     */
    public function forApproval(User $user, LegalEntity $legalEntity): Employee
    {
        $employee = $user->employees()
            ->whereLegalEntityId($legalEntity->id)
            ->active()
            ->whereNotNull('uuid')
            ->orderByRaw("CASE employee_type WHEN 'DOCTOR' THEN 0 WHEN 'SPECIALIST' THEN 1 ELSE 2 END")
            ->orderBy('employees.id')
            ->get()
            ->first(static fn (Employee $employee): bool => $user->can('createForEmployee', [Approval::class, $employee]));

        if ($employee === null) {
            throw new ApprovalVerificationException(ApprovalVerificationException::EMPLOYEE_UNAVAILABLE);
        }

        return $employee;
    }

    /**
     * Creates a new EmployeeRequest draft from prepared data.
     * This is a universal method that only handles database persistence.
     *
     * @param  array  $employeeRequestData  The prepared data for the request itself.
     * @param  LegalEntity  $legalEntity  The associated LegalEntity model.
     * @param  Employee|null  $employee  (Optional) The existing employee being edited.
     * @return EmployeeRequest
     */
    public function createEmployeeRequestDraft(array $employeeRequestData, LegalEntity $legalEntity, ?Employee $employee = null): EmployeeRequest
    {
        $employeeRequest = new EmployeeRequest();
        $employeeRequest->fill($employeeRequestData);
        $employeeRequest->status = RequestStatus::NEW;
        $employeeRequest->legalEntity()->associate($legalEntity);

        if ($employee) {
            $employeeRequest->employee()->associate($employee);
        }

        $employeeRequest->save();

        return $employeeRequest;
    }

    /**
     * Upserts one validated page of Get Employees list for the legal entity by uuid.
     *
     * Party, professional and legal entity data are not written. Status ENTERED IN ERROR is stored as ENTERED_IN_ERROR.
     * The division is resolved from division.uuid or division_id; an absent or unknown one keeps the stored value.
     * Rows with different key sets are upserted separately.
     *
     * @param  list<array<string, mixed>>  $employees  Items validated by Employee::getMany(..., withIdentity: true).
     * @param  LegalEntity  $legalEntity
     */
    public function upsertFromList(array $employees, LegalEntity $legalEntity): void
    {
        $divisionUuidOf = static fn (array $employee): mixed => Arr::get($employee, 'division.uuid')
            ?? ($employee['division_id'] ?? null);

        $divisionIds = Division::whereIn('uuid', collect($employees)->map($divisionUuidOf)->filter()->unique())
            ->pluck('id', 'uuid');

        $rows = array_map(static function (array $employee) use ($divisionIds, $divisionUuidOf, $legalEntity): array {
            $divisionUuid = $divisionUuidOf($employee);
            $row = Arr::except($employee, ['party', 'doctor', 'division', 'division_id']);
            $row['status'] = str_replace(' ', '_', $row['status']);
            $row['legal_entity_id'] = $legalEntity->id;
            $row['sync_status'] = JobStatus::PARTIAL->value;

            if (is_string($divisionUuid) && isset($divisionIds[$divisionUuid])) {
                $row['division_id'] = $divisionIds[$divisionUuid];
                $row['division_uuid'] = $divisionUuid;
            }

            ksort($row);

            return $row;
        }, $employees);

        collect($rows)
            ->groupBy(static fn (array $row): string => implode(',', array_keys($row)))
            ->each(static fn (Collection $group) => Employee::upsert($group->all(), uniqueBy: ['uuid']));
    }

    /**
     * Updates status, position, dates and is_active of the position from Get Employee details.
     *
     * The ENTERED IN ERROR status is stored as ENTERED_IN_ERROR.
     * The row must match the details uuid and keep its loaded status and end_date.
     *
     * @param  Employee  $employee  Position to update.
     * @param  EmployeeData  $data  Position data mapped from EmployeeDetails.
     * @return Employee
     * @throws UnexpectedValueException When the status is not an employee status.
     * @throws Throwable When the row does not match or the transaction fails.
     */
    public function updateEmployeeData(Employee $employee, EmployeeData $data): Employee
    {
        return DB::transaction(static function () use ($employee, $data): Employee {
            $status = Status::tryFrom(str_replace(' ', '_', $data->status));
            if (!$status?->isEmploymentStatus()) {
                throw new UnexpectedValueException('Невідомий статус посади у відповіді ЕСОЗ.');
            }

            Employee::unchangedSinceLoaded($employee, $data->uuid)->lockForUpdate()->firstOrFail();

            objectMapper()->map($data, $employee);
            $employee->status = $status;
            $employee->save();

            return $employee;
        });
    }

    /**
     * Stores the party, documents, phones and professional block of Get Employee details mapped to DTOs.
     * An uninitialized section keeps the stored rows; an empty section removes them.
     *
     * @param  Employee|EmployeeRequest  $employee
     * @param  PartyData  $party
     * @param  ProfessionalData  $professional
     * @return Employee|EmployeeRequest
     * @throws Throwable
     */
    public function saveDetails(Employee|EmployeeRequest $employee, PartyData $party, ProfessionalData $professional): Employee|EmployeeRequest
    {
        $attributes = static fn (?array $items): ?array => $items === null
            ? null
            : array_map(static fn (ModelContract $item): array => $item->toModel()->getAttributes(), $items);

        $scienceDegrees = $attributes($professional->scienceDegrees ?? null);

        return $this->updateDetails(
            $employee,
            $party->toModel()->getAttributes(),
            $attributes($party->documents ?? null),
            $attributes($party->phones ?? null),
            $attributes($professional->educations ?? null),
            $attributes($professional->specialities ?? null),
            $attributes($professional->qualifications ?? null),
            $scienceDegrees === null ? null : ($scienceDegrees[0] ?? [])
        );
    }

    /**
     * @param  Employee|EmployeeRequest  $employee  the model or identifier (ID or UUID) of the employee to update
     * @param  array  $party
     * @param  array|null  $documents  null keeps the stored documents; [] removes them.
     * @param  array|null  $phones  null keeps the stored phones; [] removes them.
     * @param  array|null  $educations
     * @param  array|null  $specialities
     * @param  array|null  $qualifications
     * @param  array|null  $scienceDegree  null keeps the stored degree; [] removes it.
     * @return Employee|EmployeeRequest Updated employee
     * @throws Throwable
     */
    public function updateDetails(
        Employee|EmployeeRequest $employee,
        array $party,
        ?array $documents,
        ?array $phones,
        ?array $educations = null,
        ?array $specialities = null,
        ?array $qualifications = null,
        ?array $scienceDegree = null,
    ): Employee|EmployeeRequest {
        $model = $employee;

        DB::transaction(function () use ($model, $party, $documents, $phones, $educations, $specialities, $qualifications, $scienceDegree) {
            $partyAttributes = array_diff_key($party, array_flip(['documents', 'phones']));

            $this->updatePartyByUuid($model, $partyAttributes);

            $model->party->syncMany('documents', $documents);
            $model->party->syncMany('phones', $phones);
            $model->syncMany('educations', $educations);
            $model->syncMany('specialities', $specialities);
            $model->syncMany('qualifications', $qualifications);

            if ($scienceDegree === []) {
                $model->scienceDegree()->delete();
            } elseif ($scienceDegree !== null) {
                $model->scienceDegree()->updateOrCreate([], $scienceDegree);
            }
        });

        return $model;
    }

    /**
     * Stores the eHealth decision on one pending request: closes a REJECTED or EXPIRED request, applies an APPROVED one
     * and leaves a request without a decision unchanged.
     *
     * @param  EmployeeRequest  $request  Pending local request.
     * @param  array  $remoteData  Validated Get Employee Request details.
     * @param  array|null  $remoteEmployee  eHealth employee of the request with its uuid, used when no local employee UUID is linked.
     * @param  array|null  $employeeDetails  Validated Get Employee details of this employee grouped by entities.
     * @return string One of the EmployeeRequest::SYNC_* outcomes.
     * @throws Throwable
     */
    public function applyRequestDecision(
        EmployeeRequest $request,
        array $remoteData,
        ?array $remoteEmployee = null,
        ?array $employeeDetails = null,
    ): string {
        $remoteStatus = RequestStatus::tryFrom($remoteData['status']);

        if (in_array($remoteStatus, [RequestStatus::REJECTED, RequestStatus::EXPIRED], true)) {
            $this->outdateRequest($request, $remoteStatus, $remoteData);

            return $remoteStatus === RequestStatus::REJECTED ? EmployeeRequest::SYNC_REJECTED : EmployeeRequest::SYNC_EXPIRED;
        }

        if (in_array($remoteStatus, [RequestStatus::NEW, RequestStatus::SIGNED], true)) {
            return EmployeeRequest::SYNC_PENDING;
        }

        if ($remoteStatus !== RequestStatus::APPROVED) {
            return EmployeeRequest::SYNC_FAILED;
        }

        $employeeUuid = $request->employee?->uuid ?? ($remoteEmployee['uuid'] ?? null);

        if ($employeeUuid === null) {
            return EmployeeRequest::SYNC_EMPLOYEE_NOT_FOUND;
        }

        $this->applyApprovedRequest($request, [
            ...$remoteData,
            ...($remoteEmployee ?? []),
            'employee_id' => $employeeUuid,
            'status' => $remoteEmployee['status'] ?? Status::APPROVED->value,
            'party_uuid' => data_get($remoteEmployee, 'party.uuid'),
        ], $employeeDetails);

        return EmployeeRequest::SYNC_APPROVED;
    }

    /**
     * Applies an APPROVED eHealth employee request in one transaction: creates or updates the local employee,
     * links the request, updates the party details, assigns the user roles, sets the request status
     * and marks the revisions of older pending edits of the employee OUTDATED.
     * The request gets applied_at from the eHealth updated_at in the application timezone and the COMPLETED sync status;
     * its inserted_at keeps the creation time.
     * The position, party and professional data are taken from Get Employee details and the employee gets
     * the COMPLETED sync status. Without the details the revision is applied and the employee stays PARTIAL until
     * its next details sync: a party without UUID gets the party UUID of the matched eHealth employee,
     * the revision science degree replaces the stored one and an absent degree removes it.
     * A request superseded by a newer applied one only gets its status, its content is not applied.
     * The employee row is locked and the revision is reloaded before this check.
     *
     * The revision is mapped by the EmployeeRequest API mapCreate(), which does not call eHealth.
     *
     * @param  EmployeeRequest  $request  Local request with its revision.
     * @param  array  $eHealthData  Validated eHealth request data; employee_id or employee_uuid and party_uuid identify the eHealth employee.
     * @param  array|null  $employeeDetails  Validated Get Employee details of the employee grouped by entities.
     * @return void
     * @throws RuntimeException When the employee UUID is missing, the applied revision has no tax ID,
     *                          or the request belongs to another employee.
     * @throws Throwable
     */
    public function applyApprovedRequest(EmployeeRequest $request, array $eHealthData, ?array $employeeDetails = null): void
    {
        Log::info('[EmployeeRepository] Start Apply.', [
            'request_uuid' => $request->uuid,
            'eHealth_status' => $eHealthData['status'] ?? 'N/A',
        ]);

        DB::transaction(function () use ($request, $eHealthData, $employeeDetails): void {
            Employee::whereKey($request->employeeId)->lockForUpdate()->first();
            $request->load('revision');

            if ($request->revision?->status === RevisionStatus::OUTDATED) {
                $request->update([
                    'status' => RequestStatus::APPROVED,
                    'applied_at' => $this->remoteAppliedAt($eHealthData),
                    'sync_status' => JobStatus::COMPLETED->value,
                ]);

                return;
            }

            $mappedLocalData = EHealth::employeeRequest()->mapCreate($request->revision->data);

            $taxId = $mappedLocalData['party']['tax_id'] ?? null;

            if (!$taxId && $employeeDetails === null) {
                Log::error(
                    '[EmployeeRepository] Critical: Tax ID is missing in revision data for approved request.',
                    ['request_id' => $request->id]
                );

                throw new RuntimeException('Cannot apply approved request: Tax ID is missing.');
            }

            $employeeUuid = $eHealthData['employee_id'] ?? ($eHealthData['employee_uuid'] ?? null);
            $partyUuid = $eHealthData['party_uuid'] ?? null;

            if (!$employeeUuid) {
                throw new RuntimeException("Critical: eHealth employee UUID is missing for Request {$request->id}");
            }

            $employee = Employee::where('uuid', $employeeUuid)->first();

            if (!$employee && $request->employeeId) {
                $employee = Employee::find($request->employeeId);
            }

            $belongsToEmployee = $employee === null || ($employeeDetails === null
                ? $this->requestMatchesEmployee($request, $employee)
                : (int) $employee->legalEntityId === (int) $request->legalEntityId);

            if (!$belongsToEmployee) {
                throw new RuntimeException('Cannot apply employee request to a different employee or position.');
            }

            $isNew = false;
            if (!$employee) {
                $isNew = true;
                Log::info("[EmployeeRepository] Creating NEW Employee locally with UUID {$employeeUuid}");

                $employee = new Employee();
                $employee->uuid = $employeeUuid;
            }

            $systemOverrides = Arr::only(
                $eHealthData,
                ['status', 'start_date', 'end_date', 'position', 'employee_type']
            );

            if (isset($eHealthData['division_id'])) {
                $divisionUuid = $eHealthData['division_id'];
                if (is_string($divisionUuid) && strlen($divisionUuid) === 36) {
                    $division = Division::where('uuid', $divisionUuid)->first();
                    if ($division) {
                        $systemOverrides['division_id'] = $division->id;
                    }
                } else {
                    $systemOverrides['division_id'] = $divisionUuid;
                }
            }

            $employee->fill(array_merge($mappedLocalData['employee'], $systemOverrides));

            if ($isNew) {
                $employee->uuid = $employeeUuid;
                $employee->legalEntityId = $request->legalEntityId;
                $employee->userId = $request->userId;
                $employee->status = $systemOverrides['status'] ?? Status::APPROVED->value;

                if ($request->partyId) {
                    $employee->partyId = $request->partyId;
                }
            }

            $employee->legalEntityUuid ??= $request->loadMissing('legalEntity')->legalEntity?->uuid;

            $employee->save();

            Log::info("[EmployeeRepository] Employee Saved. ID: {$employee->id}");

            if ($request->employeeId !== $employee->id) {
                $request->update([
                    'employee_id' => $employee->id,
                    'party_id' => $employee->partyId ?? $request->partyId,
                ]);
            }

            if ($employeeDetails === null) {
                $partyData = $mappedLocalData['party'];
                if (!$isNew && $employee->partyId) {
                    unset($partyData['uuid']);
                } elseif (blank($partyData['uuid'] ?? null) && filled($partyUuid)) {
                    $partyData['uuid'] = $partyUuid;
                }

                $this->updateDetails(
                    $employee,
                    $partyData,
                    $mappedLocalData['documents'],
                    $mappedLocalData['phones'],
                    $mappedLocalData['educations'] ?? null,
                    $mappedLocalData['specialities'] ?? null,
                    $mappedLocalData['qualifications'] ?? null,
                    $mappedLocalData['science_degree'] ?? []
                );
            } else {
                $divisionUuid = data_get($employeeDetails, 'division.uuid');
                $employee->divisionUuid = $divisionUuid;
                $employee->divisionId = $divisionUuid ? Division::whereUuid($divisionUuid)->value('id') : null;

                $this->updateEmployeeData($employee, objectMapper()->map($employeeDetails['employee'], EmployeeData::class));
                $this->saveDetails(
                    $employee,
                    objectMapper()->map($employeeDetails['party'], PartyData::class),
                    objectMapper()->map($employeeDetails['professional'], ProfessionalData::class)
                );
            }

            if (in_array($employee->status, [Status::APPROVED, Status::REORGANIZED], true)) {
                $this->assignUserRoles($employee, $request->legalEntityId, $request->userId);
            }

            $appliedAt = $this->remoteAppliedAt($eHealthData);
            $employee->insertedAt ??= $appliedAt;
            $employee->syncStatus = $employeeDetails === null ? JobStatus::PARTIAL->value : JobStatus::COMPLETED->value;
            $employee->save();

            $request->update([
                'status' => RequestStatus::APPROVED,
                'party_id' => $employee->partyId ?? $request->partyId,
                'applied_at' => $appliedAt,
                'inserted_at' => $request->insertedAt ?? $appliedAt,
                'sync_status' => JobStatus::COMPLETED->value,
            ]);

            if ($request->revision) {
                $request->revision->update(['status' => RevisionStatus::APPLIED]);
            }

            $this->markOlderPendingEditsSuperseded($request);
        });
    }

    /**
     * Stores a validated page of Get Employee Requests list without further eHealth requests: closes the rejected,
     * expired and superseded requests, marks the latest approved request of every employee PARTIAL and inserts
     * the unknown requests as PARTIAL. EmployeeRequestDetailsUpsert processes the PARTIAL requests.
     *
     * @param  list<array<string, mixed>>  $requests  Items validated by EmployeeRequest::getMany().
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    public function updateRequestsFromList(array $requests, LegalEntity $legalEntity): void
    {
        $remoteRequests = collect($requests)->keyBy('uuid');

        if ($remoteRequests->isEmpty()) {
            return;
        }

        $approvedRequests = $this->updatePendingRequestStatuses($remoteRequests, $legalEntity);

        foreach ($approvedRequests['superseded'] as $supersededRequest) {
            $this->closeListedRequest($supersededRequest, RequestStatus::APPROVED);
        }

        EmployeeRequest::whereKey($approvedRequests['apply']->pluck('id'))
            ->update(['sync_status' => JobStatus::PARTIAL->value]);

        $this->insertMissingRequests($remoteRequests, $legalEntity);
    }

    /**
     * Marks the revisions of the older pending eHealth edits of the employee of an applied request in its legal entity
     * OUTDATED. The request status stays pending until eHealth returns the decision.
     *
     * @param  EmployeeRequest  $applied  Applied request with employee and legal entity.
     * @return void
     */
    public function markOlderPendingEditsSuperseded(EmployeeRequest $applied): void
    {
        if (blank($applied->employeeId) || blank($applied->legalEntityId)) {
            return;
        }

        $olderPending = EmployeeRequest::query()
            ->with('revision')
            ->filterByLegalEntityId((int) $applied->legalEntityId)
            ->where('employee_id', $applied->employeeId)
            ->where('id', '!=', $applied->id)
            ->pendingEhealth()
            ->whereNotNull('uuid')
            ->where(function ($query) use ($applied): void {
                $query->where('created_at', '<', $applied->createdAt)
                    ->orWhere(function ($inner) use ($applied): void {
                        $inner->where('created_at', $applied->createdAt)
                            ->where('id', '<', $applied->id);
                    });
            })
            ->get();

        foreach ($olderPending as $oldRequest) {
            $oldRequest->revision?->update(['status' => RevisionStatus::OUTDATED]);
        }
    }

    /**
     * Sets a final status on a request and marks its revision OUTDATED.
     *
     * @param  EmployeeRequest  $request
     * @param  RequestStatus  $status
     * @param  array  $remoteData  Validated eHealth request data; its updated_at becomes applied_at, otherwise the current time.
     * @return void
     */
    public function outdateRequest(EmployeeRequest $request, RequestStatus $status, array $remoteData = []): void
    {
        $request->update([
            'status' => $status,
            'applied_at' => $this->remoteAppliedAt($remoteData),
        ]);
        $request->revision?->update(['status' => RevisionStatus::OUTDATED]);
    }

    /**
     * Closes the pending local requests of the legal entity that eHealth rejected or expired
     * and selects the ones it approved.
     *
     * @param  Collection<string, array>  $remoteRequests  Validated eHealth employee requests keyed by UUID.
     * @param  LegalEntity  $legalEntity
     * @return array{apply: Collection<int, EmployeeRequest>, superseded: Collection<int, EmployeeRequest>} Approved requests.
     */
    public function updatePendingRequestStatuses(Collection $remoteRequests, LegalEntity $legalEntity): array
    {
        $pendingRequests = EmployeeRequest::query()
            ->filterByLegalEntityId($legalEntity->id)
            ->pendingEhealth()
            ->whereIn('uuid', $remoteRequests->keys())
            ->with(['revision', 'employee', 'party', 'division'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $approvedRequests = collect();

        foreach ($pendingRequests as $request) {
            $remoteStatus = RequestStatus::tryFrom($remoteRequests->get($request->uuid)['status'] ?? '');

            if ($remoteStatus === RequestStatus::APPROVED) {
                $approvedRequests->push($request);

                continue;
            }

            if (!in_array($remoteStatus, [RequestStatus::REJECTED, RequestStatus::EXPIRED], true)) {
                continue;
            }

            $this->closeListedRequest($request, $remoteStatus);
        }

        return $this->partitionLatestApprovedPerEmployee($approvedRequests);
    }

    /**
     * Closes one request of the list; a failure is logged and does not stop the other requests.
     *
     * @param  EmployeeRequest  $request
     * @param  RequestStatus  $status  Final status returned by eHealth.
     * @return void
     */
    protected function closeListedRequest(EmployeeRequest $request, RequestStatus $status): void
    {
        try {
            $this->outdateRequest($request, $status);

            Log::info("[EmployeeRepository] Request status updated to {$status->value}. Request ID: {$request->id}");
        } catch (Throwable $e) {
            Log::error(
                "[EmployeeRepository] Failed to process request ID {$request->id}: " . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Keeps the newest approved request per employee; requests without employee_id are kept individually.
     *
     * @param  Collection<int, EmployeeRequest>  $approvedRequests
     * @return array{apply: Collection<int, EmployeeRequest>, superseded: Collection<int, EmployeeRequest>}
     */
    public function partitionLatestApprovedPerEmployee(Collection $approvedRequests): array
    {
        $sorted = $approvedRequests
            ->sortBy(fn (EmployeeRequest $request): array => [
                $request->createdAt?->timestamp ?? 0,
                $request->id,
            ])
            ->values();

        $apply = collect();
        $superseded = collect();

        foreach ($sorted->groupBy(
            fn (EmployeeRequest $request): string => filled($request->employeeId)
                ? 'employee-' . $request->employeeId
                : 'create-' . $request->id
        ) as $group) {
            /** @var Collection<int, EmployeeRequest> $group */
            $latest = $group->last();
            $apply->push($latest);
            $superseded = $superseded->merge($group->filter(
                fn (EmployeeRequest $request): bool => $request->id !== $latest->id
            ));
        }

        return [
            'apply' => $apply->values(),
            'superseded' => $superseded->values(),
        ];
    }

    /**
     * Inserts the eHealth employee requests that are missing in the legal entity with the PARTIAL sync status.
     *
     * @param  Collection<string, array>  $remoteRequests  Validated eHealth employee requests keyed by UUID.
     * @param  LegalEntity  $legalEntity
     * @return void
     */
    public function insertMissingRequests(Collection $remoteRequests, LegalEntity $legalEntity): void
    {
        $storedUuids = EmployeeRequest::query()
            ->filterByLegalEntityId($legalEntity->id)
            ->pluck('uuid')
            ->all();

        $rows = $remoteRequests
            ->reject(static fn (array $remoteRequest): bool => in_array($remoteRequest['uuid'], $storedUuids, true))
            ->map(static fn (array $remoteRequest): array => [
                'uuid' => $remoteRequest['uuid'],
                'inserted_at' => Carbon::parse($remoteRequest['inserted_at'] ?? now())
                    ->setTimezone(config('app.timezone'))
                    ->format('Y-m-d H:i:s'),
                'status' => $remoteRequest['status'],
                'legal_entity_id' => $legalEntity->id,
                'sync_status' => JobStatus::PARTIAL->value,
            ])
            ->values();

        if ($rows->isNotEmpty()) {
            EmployeeRequest::insert($rows->all());
        }
    }

    /**
     * Returns the eHealth request updated_at in the application timezone, or the current time when it is absent.
     *
     * @param  array  $remoteData  Validated eHealth request data.
     * @return Carbon
     */
    protected function remoteAppliedAt(array $remoteData): Carbon
    {
        return filled($remoteData['updated_at'] ?? null)
            ? Carbon::parse($remoteData['updated_at'])->setTimezone(config('app.timezone'))
            : now();
    }

    /**
     * Assigns the employee type role to the users of the employee party for every guard of the user model that has
     * this role globally or in the legal entity of the request
     * and restores the default guard and the permissions team afterwards.
     *
     * @param  Employee  $employee
     * @param  int  $legalEntityId
     * @param  int|null  $requestUserId  User of the request, linked to the party when it has none.
     * @return void
     */
    protected function assignUserRoles(Employee $employee, int $legalEntityId, ?int $requestUserId = null): void
    {
        if ($requestUserId && $employee->partyId) {
            $user = User::find($requestUserId);
            if ($user && !$user->partyId) {
                $user->partyId = $employee->partyId;
                $user->save();
            }
        }

        $users = $employee->party->users()->get();

        if ($users->isEmpty() && $requestUserId) {
            $requestUser = User::find($requestUserId);

            if ($requestUser) {
                $users = collect([$requestUser]);
            }
        }

        if ($users->isEmpty()) {
            return;
        }

        $roleName = $employee->employeeType;
        $guards = $roleName
            ? Role::whereName($roleName)
                ->whereIn('guard_name', activeGuards())
                ->where(static fn (Builder $query) => $query->whereNull('legal_entity_id')->orWhere('legal_entity_id', $legalEntityId))
                ->pluck('guard_name')
                ->unique()
                ->all()
            : [];
        $savedGuard = Auth::getDefaultDriver();
        $savedTeamId = getPermissionsTeamId();

        try {
            foreach ($users as $user) {
                $employee->users()->syncWithoutDetaching([$user->id]);

                if (!$user->partyId && $employee->partyId) {
                    $user->partyId = $employee->partyId;
                    $user->save();
                }

                if (!$roleName) {
                    continue;
                }

                setPermissionsTeamId($legalEntityId);

                foreach (array_intersect($guards, Guard::getNames($user)->all()) as $guard) {
                    if ($user->load('roles')->roles->where('guard_name', $guard)->contains('name', $roleName)) {
                        continue;
                    }

                    Auth::shouldUse($guard);
                    $user->assignRole($roleName);
                }
            }
        } finally {
            Auth::shouldUse($savedGuard);
            setPermissionsTeamId($savedTeamId);
        }
    }

    /**
     * Returns a Query Builder for Parties, sorted by the latest activity date.
     *
     * Mechanism:
     * Builds a query for parties linked to employees of a legal entity, ordered by latest employee activity.
     *
     * @param  int  $legalEntityId
     * @return Builder|QueryBuilder
     */
    public function getPartiesWithLatestActivityQuery(int $legalEntityId): Builder|QueryBuilder
    {
        $employeesQuery = Employee::selectRaw('party_id, MAX(updated_at) as last_employee_at')
            ->where('legal_entity_id', $legalEntityId)
            ->groupBy('party_id');

        return Party::query()
            ->select('parties.*')
            ->addSelect([
                'emp_stat.last_employee_at',
            ])
            ->leftJoinSub($employeesQuery, 'emp_stat', 'parties.id', '=', 'emp_stat.party_id')
            ->with([
                'phones',
                'employees' => fn ($q) => $q
                    ->where('legal_entity_id', $legalEntityId)
                    ->orderByDesc('updated_at')
                    ->with(['division']),
            ])
            ->orderByRaw("COALESCE(emp_stat.last_employee_at, '1970-01-01') DESC");
    }

    /**
     * The logic behind the party update or create is as follows:
     * 1. Check party by UUID. Possible scenario: the party already exists in the system
     * 2. If user already has a party, update it.
     * 3. If user does not have a party, but there is a party with the same UUID, update it and establish the relation.
     * 4. If neither of the above, create a new party and establish the relation.
     * 5. If the model is linked to a different Party than the one that already owns this UUID,
     *    relink to that Party and update it. Never copy the UUID onto the currently linked row.
     */
    protected function updatePartyByUuid(Employee|EmployeeRequest $model, array $party): void
    {
        unset($party['email']);
        $partyUuid = Arr::get($party, 'uuid');
        // A missing uuid must not become WHERE uuid IS NULL: that row is a different person
        // created moments earlier, and the next hire would overwrite their name.
        $partyByUuid = is_string($partyUuid) && $partyUuid !== ''
            ? Party::whereUuid($partyUuid)->first()
            : null;

        // If the model doesn't have a party and party doesn't exist, create new one. It's a brand-new person
        if (!$partyByUuid && !$model->party) {
            $newParty = new Party($party);
            $newParty->save();
            $model->party()->associate($newParty)->save();

            // If the model doesn't have a related party but the party already exists, update it and relate - the scenario of a new employee with already created person/party
        } elseif ($partyByUuid && !$model->party) {
            $partyByUuid->update($party);
            $model->party()->associate($partyByUuid)->save();

            // The model already has a related party, update it and change the UUID - the case when eHealth creates another party, probably merge scenario
        } elseif (!$partyByUuid && $model->party) {
            $model->party()->update($party);

            // Both the model and the party exist, check if they are the same
        } elseif ($partyByUuid && $model->party) {

            // If both the ID and UUID are the same, just update
            if ($partyByUuid->id === $model->party->id && $partyByUuid->uuid === $model->party->uuid) {
                $model->party()->update($party);
            } else {
                // party()->update() is a mass update constrained to the current party_id
                // at the moment party() is called. Writing this payload there copies the
                // eHealth UUID onto the draft row and hits parties_uuid_unique.
                // Relink first, then update the row that already owns the UUID.
                $previousPartyUuid = $model->party->uuid;
                $previousPartyId = $model->partyId;

                $model->party()->associate($partyByUuid)->save();
                $partyByUuid->update($party);

                if ($model instanceof Employee) {
                    EmployeeRequest::whereEmployeeId($model->id)
                        ->whereLegalEntityId($model->legalEntityId)
                        ->wherePartyId($previousPartyId)
                        ->update(['party_id' => $partyByUuid->id]);
                }

                Log::warning('Potential party merge scenario detected', [
                    'model_party_uuid' => $previousPartyUuid,
                    'ehealth_party_uuid' => $partyByUuid->uuid,
                    'updated_with_ehealth_data' => true,
                    'relinked_to_existing_party' => true,
                ]);
            }
        }
    }
}
