<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use Throwable;
use Carbon\Carbon;
use App\Classes\eHealth\Api\Responses\Collections\ApprovalDetails;
use App\Classes\eHealth\Api\Responses\Collections\ApprovalGetMany;
use App\Models\User;
use App\Models\CarePlan;
use App\Enums\JobStatus;
use App\Models\EhealthJob;
use App\Dto\Approval\ModelRequest;
use App\Enums\MedicalEvents\ApprovalOperation;
use App\Enums\ResourceType;
use App\Models\LegalEntity;
use App\Models\EhealthLink;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use App\Models\Person\Person;
use App\Models\Employee\Employee;
use Illuminate\Support\Facades\DB;
use App\Enums\Person\ApprovalStatus;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Relations\AuthenticationMethod;
use App\Repositories\Repository;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Exceptions\MedicalEvents\ApprovalVerificationException;

/**
 * @property Approval $model
 */
class ApprovalRepository extends BaseRepository
{
    /**
     * Store the requested approval of the care plan with the link its creation is followed by.
     *
     * @param  ModelRequest  $data
     * @param  CarePlan  $carePlan
     * @param  ApprovalOperation  $operation
     * @return EhealthLink|null  Null when the employee already has an approval of the care plan or is waiting for it
     * @throws Throwable
     */
    public function saveRequest(ModelRequest $data, CarePlan $carePlan, ApprovalOperation $operation): ?EhealthLink
    {
        return $this->storageTransaction(function () use ($data, $carePlan, $operation): ?EhealthLink {
            CarePlan::whereKey($carePlan->id)->lockForUpdate()->firstOrFail();

            $isRequested = $carePlan->approvals()
                ->grantedToEmployee($data->grantedTo->identifier->value)
                ->whereAccessLevel($data->accessLevel)
                ->whereRelation('ehealthLinks', 'status', JobStatus::PENDING->value)
                ->exists();

            if ($isRequested) {
                return null;
            }

            $approval = new Approval([
                'uuid' => (string) Str::uuid(),
                'granted_to_type' => ResourceType::EMPLOYEE->value,
                'is_verified' => false,
            ]);
            objectMapper()->map($data, $approval);
            $approval->grantedTo()->associate(MedicalEventsRepository::identifier()->store($data->grantedTo->identifier));
            $carePlan->approvals()->save($approval);

            return $this->startOperation($approval, $operation);
        });
    }

    /**
     * Store the link a request about the approval is followed by, before the request is sent to eHealth.
     *
     * @param  Approval  $approval
     * @param  ApprovalOperation  $operation
     * @return EhealthLink
     * @throws Throwable
     */
    public function startOperation(Approval $approval, ApprovalOperation $operation): EhealthLink
    {
        return $this->storageTransaction(function () use ($approval, $operation): EhealthLink {
            $link = $this->attachEhealthLink($approval, ['href' => null]);
            $link->job->update(['request_data' => ['operation' => $operation->value]]);

            return $link;
        });
    }

    /**
     * Store that the approval gives access.
     *
     * @param  Approval  $approval
     * @return void
     */
    public function markAsVerified(Approval $approval): void
    {
        $approval->update(['is_verified' => true, 'status' => ApprovalStatus::ACTIVE->value]);
    }

    /**
     * Store the approval of the care plan as eHealth created it. When a synchronization has already stored it, the requested
     * record is replaced by the synchronized one. A creation finished after the approval was confirmed does not take the access back.
     *
     * @param  EhealthLink  $link
     * @param  ApprovalDetails  $data
     * @return Approval
     * @throws InvalidArgumentException  When eHealth returned an approval of another record
     * @throws Throwable
     */
    public function saveCreated(EhealthLink $link, ApprovalDetails $data): Approval
    {
        return $this->storageTransaction(function () use ($link, $data): Approval {
            $data = new ApprovalDetails($data);
            $approval = $link->linkable;
            $synced = Approval::whereUuid($data['id'])->whereKeyNot($approval->id)->first();

            if ($synced !== null && !$synced->approvable->is($approval->approvable)) {
                throw new InvalidArgumentException('The created approval belongs to another record.');
            }

            if ($synced !== null) {
                $data['authorize_with'] ??= $approval->authorizeWith;
                $approval->ehealthLinks()->update(['linkable_id' => $synced->id]);
                $approval->delete();
                $approval = $synced;
            }

            $remoteStatus = ApprovalStatus::resolve($data['status'] ?? null);
            $isDenied = isset($data['status']) && $remoteStatus?->isGranted() !== true && $remoteStatus?->isAwaitingPatient() !== true;

            if (!$isDenied && !$data['is_verified']) {
                $data['is_verified'] = $approval->grantsAccess();
                $data['status'] = $data['is_verified'] ? ApprovalStatus::ACTIVE->value : ApprovalStatus::PENDING->value;
            }

            $this->sync($data, $approval->approvable, $approval);
            $link->processingData()->create(['response_data' => $data->all()]);

            return $approval->refresh();
        });
    }

    public function verifiedCarePlanReadRequests(Person $person, string $employeeUuid, array $uuids): Collection
    {
        return Approval::getByModel($person)->whereAccessLevel('read')->where('is_verified', true)
            ->whereIn('status', [ApprovalStatus::ACTIVE->value, ApprovalStatus::APPROVED->value])
            ->whereFuture('expires_at')
            ->whereHas('grantedTo', static fn (Builder $query) => $query->whereValue($employeeUuid))
            ->with(['ehealthLinks.job', 'grantedResourceIdentifiers.type.coding'])->latest('id')->get()
            ->filter(fn (Approval $approval): bool => array_intersect($uuids, $this->carePlanReadRequestUuids($approval)) !== [])
            ->values();
    }

    public function markUnavailable(Approval $approval): void
    {
        $approval->update(['status' => ApprovalStatus::INACTIVE->value, 'expires_at' => now()]);
    }

    public function markCancelled(string $uuid): void
    {
        Approval::whereUuid($uuid)->update([
            'status' => ApprovalStatus::TERMINATED->value,
            'expires_at' => now(),
        ]);
    }

    public function recordPatientRequest(EhealthLink $link, array $request): void
    {
        $link->job->update(['request_data' => $request]);
    }

    public function carePlanReadRequestUuids(Approval $approval): array
    {
        $approval->loadMissing(['ehealthLinks.job', 'grantedResourceIdentifiers.type.coding']);
        // Requested resources describe pending consent only; verified access uses the actual granted resources.
        $pendingLinks = $approval->getAttribute('is_verified') ? [] : $approval->ehealthLinks->sortByDesc('id');
        foreach ($pendingLinks as $link) {
            $resources = data_get($link->job?->request_data, 'resources');
            if (is_array($resources) && $resources !== []
                && collect($resources)->every(static fn (array $resource): bool => data_get($resource, 'identifier.type.coding.0.code') === CarePlan::RESOURCE_TYPE)) {
                return array_values(array_unique(array_column(array_column($resources, 'identifier'), 'value')));
            }
        }

        return ($approval->grantedResourceIdentifiers->isNotEmpty()
            && $approval->grantedResourceIdentifiers->every(static fn (Identifier $identifier): bool => $identifier->type->first()?->coding->contains('code', CarePlan::RESOURCE_TYPE) === true))
                ? $approval->grantedResourceIdentifiers->pluck('value')->unique()->values()->all()
                : [];
    }

    public function pendingCarePlanReadRequest(Person $person, string $employeeUuid, array $uuids): ?Approval
    {
        $requests = Approval::getByModel($person)->whereAccessLevel('read')->where('is_verified', false)
            ->whereHas('grantedTo', static fn ($query) => $query->whereValue($employeeUuid))
            ->whereIn('status', ApprovalStatus::PENDING_OR_GRANTED_VALUES)
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with(['ehealthLinks.job', 'grantedResourceIdentifiers.type.coding'])->latest('id')->get();

        return $requests->first(function (Approval $approval) use ($uuids): bool {
            $link = $approval->ehealthLinks->sortByDesc('id')->first();
            if ($link?->status === JobStatus::FAILED->value || $link?->job?->status === JobStatus::FAILED->value) {
                return false;
            }

            return array_intersect($uuids, $this->carePlanReadRequestUuids($approval)) !== [];
        });
    }

    protected const int SMS_CODE_ALIVE_MINUTES = 14;

    protected string $employeeUuid;

    public function __construct(Model $model)
    {
        parent::__construct($model);
    }

    public function hasPendingCreation(Model $model, ?string $employeeUuid): bool
    {
        return Approval::getByModel($model)
            ->whereHas('grantedTo', fn ($query) => $query->whereValue($employeeUuid))
            ->whereNull('uuid')
            ->whereIn('status', [ApprovalStatus::PENDING->value, ApprovalStatus::NEW->value])
            ->where('is_verified', false)
            ->exists();
    }

    public function hasVerifiedPersonApproval(Person $person, User $user, LegalEntity $legalEntity): bool
    {
        return Approval::getByModel($person)
            ->whereHas('grantedTo', static fn ($query) => $query->whereIn(
                'value',
                $user->employees()->whereLegalEntityId($legalEntity->id)->active()->pluck('uuid')
            ))
            ->whereNotNull('uuid')
            ->whereFuture('expires_at')
            ->whereIn('status', [ApprovalStatus::ACTIVE->value, ApprovalStatus::APPROVED->value])
            ->isVerified()
            ->exists();
    }

    /**
     * Resolve an unverified approval for verification or SMS resend.
     * Select by current employee when given an approvable model.
     *
     * @throws ApprovalVerificationException When the approval is unavailable for verification or SMS resend.
     * @return Approval
     */
    public function findApprovalForVerification(Model $model): Approval
    {
        if ($model instanceof Approval) {
            $approval = $model;
        } else {
            $employee = Repository::employee()->forApproval(Auth::user(), legalEntity());
            $approvals = Approval::getByModel($model)
                ->whereHas('grantedTo', fn ($query) => $query->whereValue($employee->uuid))
                ->latest('id');

            $approval = (clone $approvals)
                ->whereNotNull('uuid')
                ->whereFuture('expires_at')
                ->whereIn('status', ApprovalStatus::PENDING_OR_GRANTED_VALUES)
                ->where('is_verified', false)
                ->first() ?? $approvals->first();
        }

        if ($approval === null) {
            throw new ApprovalVerificationException(ApprovalVerificationException::NOT_FOUND);
        }

        if ($approval->status === JobStatus::FAILED->value) {
            $link = $approval->ehealthLinks()
                ->where('status', JobStatus::FAILED->value)
                ->latest('id')
                ->first();

            throw new ApprovalVerificationException(ApprovalVerificationException::CREATION_FAILED, error: $link?->error);
        }

        if (!$approval->uuid) {
            throw new ApprovalVerificationException(ApprovalVerificationException::CREATION_PENDING);
        }

        $status = ApprovalStatus::resolve($approval->status);

        if ($status === null || $status === ApprovalStatus::INACTIVE) {
            throw new ApprovalVerificationException(ApprovalVerificationException::UNAVAILABLE, status: $approval->status);
        }

        if ($approval->expiresAt?->isPast() === true) {
            throw new ApprovalVerificationException(ApprovalVerificationException::EXPIRED);
        }

        if ($approval->getAttribute('is_verified')) {
            throw new ApprovalVerificationException(ApprovalVerificationException::ALREADY_VERIFIED);
        }

        return $approval;
    }

    /**
     * Store all the approvals eHealth has for the care plan and make the other stored ones inactive, except those
     * eHealth is still processing. An approval of several records stays with the patient it belongs to.
     *
     * @param  CarePlan  $carePlan
     * @param  ApprovalGetMany  $approvals  Approvals from every page of the list
     * @return void
     * @throws InvalidArgumentException  When an approval is stored for another patient
     * @throws Throwable
     */
    public function saveCarePlanApprovals(CarePlan $carePlan, ApprovalGetMany $approvals): void
    {
        $this->storageTransaction(function () use ($carePlan, $approvals): void {
            $uuids = $approvals->toBase()->pluck('id');
            $storedApprovals = Approval::whereIn('uuid', $uuids)->with('approvable')->get()->keyBy('uuid');

            foreach ($approvals as $data) {
                $approval = $storedApprovals->get($data['id']);
                $owner = $approval?->approvable instanceof Person ? $approval->approvable : $carePlan;

                if ($owner instanceof Person && $owner->id !== $carePlan->personId) {
                    throw new InvalidArgumentException('The approval belongs to another patient.');
                }

                $this->sync($data, $owner, $approval);
            }

            $carePlan->approvals()
                ->whereNotIn('uuid', $uuids)
                ->whereDoesntHave('ehealthLinks.job', static fn(Builder $job): Builder => $job
                    ->whereIn('status', [JobStatus::PENDING->value, JobStatus::PROCESSING->value]))
                ->update(['status' => ApprovalStatus::INACTIVE->value]);
        });
    }

    /**
     * Attach an EhealthLink to an Approval after a 202 async response.
     *
     * @param  array{href: string}  $link  The link object from the eHealth 202 response.
     */
    public function attachEhealthLink(Approval $approval, array $link): EhealthLink
    {
        $job = EhealthJob::create([
            'processing_method' => 'ASYNC',
            'status' => 'PENDING',
        ]);

        return EhealthLink::create([
            'linkable_type' => Approval::class,
            'linkable_id' => $approval->id,
            'ehealth_job_id' => $job->id,
            'entity' => 'job',
            'href' => $link['href'],
            'status' => 'PENDING',
        ]);
    }

    /**
     * Build a formatted eHealth API request payload for an approval.
     *
     * Iterates over the provided payload data and transforms each entry according
     * to its entity type. Identifier-based entities are wrapped via
     * {@see prepareIdentifierToRequest()}. Array entities (`resources`,
     * `resource_types`) are mapped element-by-element. `access_level` defaults
     * to `'read'` when not provided. `authorize_with` is omitted from the
     * returned payload when empty.
     *
     * Supported entity keys: `resources`, `resource_types`, `service_request`,
     * `forbidden_group`, `diagnoses_group`, `service_group`, `patient`,
     * `composition`, `child_resource`, `granted_to`, `created_by`, `person`,
     * `access_level`, `authorize_with`. Unknown keys are silently ignored.
     *
     * @param  array<string, mixed>  $payloadData  Associative array of entity key → raw data.
     * @return array<string, mixed> Formatted payload ready for the eHealth API.
     *
     * @see https://ehealthmedicaleventsapi.docs.apiary.io/#reference/approvals/create-approval/create-approval
     */
    public function formatEHealthRequest(array $payloadData): array
    {
        $payload = [];

        // If 'authorize_with' is present but empty, remove it from the payload
        // eHealth will use the default authentication method in this case, so we don't need to send an empty value.
        if (\array_key_exists('authorize_with', $payloadData) && empty($payloadData['authorize_with'])) {
            unset($payloadData['authorize_with']);
        }

        foreach ($payloadData as $entity => $entityData) {
            match ($entity) {
                'resources' => $payload[$entity] = array_map(fn (array $identifier) => $this->prepareIdentifierToRequest($identifier), $entityData),
                'resource_types' => $payload[$entity] = array_map(fn (array $codeableConcept) => $this->prepareCodeableConceptToRequest($codeableConcept)['type'], $entityData),
                'service_request', 'forbidden_group', 'diagnoses_group', 'service_group', 'patient', 'composition',
                'child_resource', 'granted_to', 'created_by', 'person' => $payload[$entity] = $this->prepareIdentifierToRequest($entityData),
                'access_level' => $payload[$entity] = $entityData ?: 'read',
                'authorize_with' => $payload[$entity] = $entityData ?: null,
                default => null,
            };
        }

        if (empty($payloadData['access_level'])) {
            $payload['access_level'] = 'read';
        }

        return $payload;
    }

    public function storePending(Person $person, array $payload, Employee $creator): Approval
    {
        return DB::transaction(function () use ($person, $payload, $creator): Approval {
            $creatorUuid = $payload['created_by']['identifier']['value'];
            $recipientUuid = $payload['granted_to']['identifier']['value'];
            $recipientType = $payload['granted_to']['identifier']['type']['coding'][0]['code'];

            $createdBy = MedicalEventsRepository::identifier()->store(
                $creatorUuid,
                $creator->fullName
            );

            $grantedTo = MedicalEventsRepository::identifier()->store(
                $recipientUuid,
                $recipientType === 'employee' ? $creator->fullName : legalEntity()->name
            );

            return $this->model->create([
                'uuid' => (string) Str::uuid(),
                'approvable_type' => Person::class,
                'approvable_id' => $person->id,
                'created_by_id' => $createdBy->id,
                'granted_to_id' => $grantedTo->id,
                'granted_to_type' => $recipientType,
                'authorize_with' => $payload['authorize_with'],
                'status' => ApprovalStatus::PENDING->value,
                'access_level' => $payload['access_level'],
                'is_verified' => false,
            ]);
        });
    }

    /**
     * Create approval model and store its data and relations data to DB.
     *
     * @param  array  $data
     * @param  Model  $approvableModel
     * @return Approval
     * @throws Throwable
     */
    public function create(array $data, Model $approvableModel): ?Approval
    {
        $approval = DB::transaction(function () use ($data, $approvableModel) {
            $modelType = get_class($approvableModel);
            $modelId = $approvableModel->id;

            $grantedTo = null;
            $grantedToType = null;
            if (isset($data['granted_to'])) {
                $grantedTo = $this->resolveIdentifier(Arr::get($data, 'granted_to.identifier.value'));
                $grantedToType = Arr::get($data, 'granted_to.identifier.type.coding.0.code', null);

                MedicalEventsRepository::codeableConcept()->attach($grantedTo, $data['granted_to']);
            }

            $createdBy = null;
            if (isset($data['created_by'])) {
                $createdBy = $this->resolveIdentifier(Arr::get($data, 'created_by.identifier.value'));

                MedicalEventsRepository::codeableConcept()->attach($createdBy, $data['created_by']);
            }

            $reason = null;
            if (isset($data['reason'])) {
                $reason = $this->resolveIdentifier(Arr::get($data, 'reason.identifier.value'));

                MedicalEventsRepository::codeableConcept()->attach($reason, $data['reason']);
            }

            $authMethod = AuthenticationMethod::getByModelAndUuid($approvableModel)->first();

            $approval = $this->model->create([
                'uuid' => $data['uuid'] ?? ($data['id'] ?? null),
                'approvable_id' => $modelId,
                'approvable_type' => $modelType,
                'created_by_id' => $createdBy->id,
                'granted_to_id' => $grantedTo->id,
                'granted_to_type' => $grantedToType,
                'granted_by_id' => null,
                'authorize_with' => $data['authorize_with'] ?? null,
                'authentication_method_id' => $authMethod?->id,
                'reason_id' => $reason?->id,
                'status' => ApprovalStatus::forStorage($data['status'] ?? null),
                'access_level' => $data['access_level'] ?? 'read',
                'is_verified' => $data['is_verified'] ?? false,
                'expires_at' => $data['expires_at'] ?? null,
            ]);

            if (isset($data['granted_resources'])) {
                foreach ($data['granted_resources'] as $grantedResourceData) {
                    $identifier = $this->resolveIdentifier(Arr::get($grantedResourceData, 'identifier.value'));

                    MedicalEventsRepository::codeableConcept()->attach($identifier, $grantedResourceData);

                    $approval->grantedResources()->create(['granted_to_id' => $identifier->id]);
                }
            }

            if (isset($data['granted_resource_types'])) {
                foreach ($data['granted_resource_types'] as $grantedResourceTypeData) {
                    $grantedResourceType = MedicalEventsRepository::coding()->store(Arr::get($grantedResourceTypeData, 'coding'));

                    $approval->grantedResourceTypes()->create(['codeable_concept_id' => $grantedResourceType->id]);
                }
            }

            return $approval;
        });

        return $approval;
    }

    /**
     * Sync approval data and related data by updating or creating.
     *
     * @param  Model  $approvalModel
     * @param  ApprovalDetails  $modelData
     * @return void
     * @throws Throwable
     */
    public function sync(ApprovalDetails $modelData, Model $approvableModel, ?Approval $approvalModel = null): void
    {
        DB::transaction(function () use ($approvalModel, $modelData, $approvableModel) {
            $approvalModelUuid = $modelData['uuid'] ?? ($modelData['id'] ?? null);

            $approvalQuery = $approvalModel?->newQuery() ?? Approval::query();
            $existing = $approvalQuery
                ->when(
                    $approvalModel?->id !== null,
                    static fn ($query) => $query->where('id', $approvalModel->id),
                    static fn ($query) => $query->where('uuid', $approvalModelUuid)
                )
                ->withAllRelations()
                ->with('grantedResourceIdentifiers.type.coding')
                ->first();

            $createdBy = $this->syncIdentifier($existing, $modelData['created_by'] ?? null, 'createdBy');

            $grantedTo = $this->syncIdentifier($existing, $modelData['granted_to'] ?? null, 'grantedTo');

            $reason = $this->syncIdentifier($existing, $modelData['reason'] ?? null, 'reason');

            $grantedToType = Arr::get($modelData, 'granted_to.identifier.type.coding.0.code')
                ?? $existing?->grantedToType
                ?? 'legal_entity';

            $grantedToId = $grantedTo?->id
                ?? $existing?->grantedToId;

            $authMethod = AuthenticationMethod::getByModelAndUuid($approvableModel)->first();

            $approvalData = [
                'uuid' => $approvalModelUuid,
                'approvable_id' => $approvableModel->id,
                'approvable_type' => get_class($approvableModel),
                'created_by_id' => $createdBy?->id,
                'granted_to_id' => $grantedToId,
                'granted_to_type' => $grantedToType,
                'granted_by_id' => null,
                'authorize_with' => $modelData['authorize_with'] ?? $existing?->authorizeWith,
                'authentication_method_id' => $authMethod?->id,
                'reason_id' => $reason?->id,
                'status' => isset($modelData['status'])
                    ? ApprovalStatus::forStorage($modelData['status'])
                    : (($modelData['is_verified'] ?? false) === true ? ApprovalStatus::ACTIVE->value : ($existing?->status ?? ApprovalStatus::PENDING->value)),
                'access_level' => $modelData['access_level'] ?? $existing?->accessLevel ?? 'read',
                'is_verified' => $modelData['is_verified'] ?? false,
                'expires_at' => isset($modelData['expires_at']) ? convertToLocalTimezone($modelData['expires_at']) : $existing?->expiresAt,
            ];

            if ($existing) {
                $existing->update($approvalData);
                $approval = $existing;
            } else {
                $approval = $this->model->create($approvalData);
            }

            if (isset($modelData['granted_resources'])) {
                $this->syncResourceEntity(
                    $approval,
                    'grantedResources',
                    'granted_to_id',
                    $this->syncIdentifiers($existing, $modelData['granted_resources'] ?? [], 'grantedResourceIdentifiers')
                );
            }

            if (isset($modelData['granted_resource_types'])) {
                $this->syncResourceEntity(
                    $approval,
                    'grantedResourceTypes',
                    'codeable_concept_id',
                    $this->syncCodeableConcepts($existing, $modelData['granted_resource_types'] ?? [], 'grantedResourceTypesIdentifiers')
                );
            }

            $approval->refresh();
        });
    }

    /**
     * Sync approvals data and related data by updating or creating.
     *
     * @param  Person  $patient
     * @param  ApprovalGetMany  $approvals
     * @return void
     * @throws Throwable
     */
    public function syncMany(Person $patient, ApprovalGetMany $approvals): void
    {
        DB::transaction(function () use ($patient, $approvals): void {
            $existing = Approval::query()
                ->with('approvable')
                ->whereIn('uuid', $approvals->toBase()->pluck('id'))
                ->get()
                ->keyBy('uuid');

            foreach ($approvals as $data) {
                $approval = $existing->get($data['id']);

                $this->sync(
                    $data,
                    $approval?->approvable ?? $patient,
                    $approval
                );
            }
        });
    }

    /**
     * Wrap a raw identifier array into the eHealth FHIR identifier request structure.
     *
     * @param  array{type: array, value: string}  $identifier  Raw identifier with `type` (codeable concept) and `value` (UUID).
     * @return array{identifier: array{type: array, value: string}}
     */
    protected function prepareIdentifierToRequest(array $identifier): array
    {
        return [
            'identifier' => [
                'type' => $this->prepareCodeableConceptToRequest($identifier['type']),
                'value' => $identifier['value']
            ]
        ];
    }

    /**
     * Format a codeable concept array into the eHealth API `type` structure.
     *
     * @param  array{coding: array, text?: string}  $codeableConceptData
     * @return array{type: array{coding: array, text: string}}
     */
    protected function prepareCodeableConceptToRequest(array $codeableConceptData): array
    {
        return [
                'coding' => $this->prepareCodingToRequest($codeableConceptData['coding']),
                'text' => $codeableConceptData['text'] ?? ''
        ];
    }

    /**
     * Normalize a coding array for the eHealth API.
     *
     * Falls back to `'eHealth/resources'` as the system when `code` is empty.
     *
     * @param  array<int, array{system: string, code: string}>  $codingData
     * @return array<int, array{system: string, code: string}>
     */
    protected function prepareCodingToRequest(array $codingData): array
    {
        return array_map(static fn (array $coding) => [
                'system' => empty($coding['system']) ? 'eHealth/resources' : $coding['system'],
                'code' => $coding['code']
            ], $codingData);
    }

    protected function resolveIdentifier(?string $uuid = null): ?Identifier
    {
        if (!$uuid) {
            return null;
        }

        $identifier = Identifier::where('value', $uuid)->first();

        if (!$identifier) {
            $identifier = MedicalEventsRepository::identifier()->store($uuid);
        }

        return $identifier;
    }

    /**
     * Sync a HasMany child collection by a single FK attribute.
     *
     * Compares the current values of $relationAttribute on the child rows against
     * $newIds, deletes rows whose attribute value is no longer present, and creates
     * new rows for IDs that are not yet stored.
     *
     * @param  Model  $model  The parent model that owns the HasMany relation.
     * @param  string  $relation  The HasMany relation name on $model (e.g. 'grantedResources').
     * @param  string  $relationAttribute  The FK column on the child table to compare (e.g. 'granted_to_id').
     * @param  array  $newIds  Desired set of IDs for $relationAttribute.
     * @return void
     */
    protected function syncResourceEntity(Model $model, string $relation, string $relationAttribute, array $newIds): void
    {
        $currentIds = $model->{$relation}()->pluck($relationAttribute)->toArray();

        $toDelete = array_diff($currentIds, $newIds);
        $toAdd = array_diff($newIds, $currentIds);

        if ($toDelete) {
            $model->{$relation}()->whereIn($relationAttribute, $toDelete)->delete();
        }

        foreach ($toAdd as $id) {
            $model->{$relation}()->create([$relationAttribute => $id]);
        }
    }

    /**
     * Determine whether the SMS verification code for the given approval is still valid.
     *
     * A code is considered alive if fewer than {@see SMS_CODE_ALIVE_MINUTES} minutes
     * have elapsed since the approval was last updated.
     *
     * @param  Approval  $approval
     * @return bool `true` if the code has not yet expired, `false` otherwise.
     */
    public function isSmsCodeAlive(Approval $approval): bool
    {
        $timestamp = $approval->updated_at;

        return !Carbon::parse($timestamp)->addMinutes(self::SMS_CODE_ALIVE_MINUTES)->isPast();
    }
}
