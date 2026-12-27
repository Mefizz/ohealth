<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Dto\ServiceRequest\Model as ServiceRequestData;
use App\Dto\ServiceRequest\ModelProcessed as ServiceRequestProcessedData;
use App\Dto\ServiceRequest\ModelUpdate as ServiceRequestUpdateData;
use App\Enums\JobStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Exceptions\MedicalEvents\ClinicalStorageException;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\EhealthLink;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Throwable;

/**
 * @property ServiceRequestRequest $model
 */
class ServiceRequestRequestRepository extends BaseRepository
{
    public function __construct(ServiceRequestRequest $model)
    {
        parent::__construct($model);
    }

    /**
     * Store a service request mapped from an eHealth response with its concepts, references, quantities and period.
     * The related records of a stored service request are updated in place.
     *
     * @param  ServiceRequestData  $data
     * @param  ServiceRequestRequest  $record
     * @return ServiceRequestRequest
     * @throws Throwable
     */
    public function save(ServiceRequestData $data, ServiceRequestRequest $record): ServiceRequestRequest
    {
        return $this->storageTransaction(function () use ($data, $record): ServiceRequestRequest {
            objectMapper()->map($data, $record);

            $this->syncPriority($record, $data->priorityCode);
            $record->intent()->associate(Coding::firstOrCreate(['system' => self::REQUEST_INTENT_SYSTEM, 'code' => $data->intentCode]));
            $record->category()->associate($this->syncCodeableConcept($record, $data->categoryConcept, 'category'));
            $record->performerType()->associate($this->syncCodeableConcept($record, $data->performerTypeConcept, 'performerType'));
            $record->statusReasonConcept()->associate($this->syncCodeableConcept($record, $data->statusReasonConcept, 'statusReasonConcept'));
            $record->quantityQuantity()->associate(MedicalEventsRepository::quantity()->replaceComplete($record->quantityQuantity, $data->quantityQuantity?->toArray()));
            $record->remainingQuantity()->associate(MedicalEventsRepository::quantity()->replaceComplete($record->remainingQuantity, $data->remainingQuantity?->toArray()));
            $record->codeReference()->associate($this->storeReference($record->codeReference, $data->codeReference));
            $record->programReference()->associate($this->storeReference($record->programReference, $data->programReference));
            $record->subjectReference()->associate($this->storeReference($record->subjectReference, $data->subjectReference));
            $record->context()->associate($this->storeReference($record->context, $data->contextReference));
            $record->requesterEmployee()->associate($this->storeReference($record->requesterEmployee, $data->requesterEmployee));
            $record->requesterLegalEntity()->associate($this->storeReference($record->requesterLegalEntity, $data->requesterLegalEntity));
            $record->performer()->associate($this->storeReference($record->performer, $data->performerReference));
            $record->locationReference()->associate($this->storeReference($record->locationReference, $data->locationReference));
            $record->touch('details_synced_at');

            MedicalEventsRepository::period()->sync(
                $record,
                array_filter([$data->startedAt, $data->endedAt]) === [] ? null : ['start' => $data->startedAt, 'end' => $data->endedAt],
                'occurrencePeriod'
            );

            $this->syncPivot($record, 'basedOnReferences', $this->storeReferences($record->basedOnReferences, $data->basedOnReferences));
            $this->syncPivot($record, 'supportingInfoReferences', $this->storeReferences($record->supportingInfoReferences, $data->supportingInfoReferences));
            $this->syncPivot($record, 'reasonReferences', $this->storeReferences($record->reasonReferences, $data->reasonReferences));
            $this->syncPivot($record, 'permittedReferences', $this->storeReferences($record->permittedReferences, $data->permittedReferences));
            $this->syncPivot($record, 'specimenReferences', $this->storeReferences($record->specimenReferences, $data->specimenReferences));
            $this->syncPivot($record, 'focusReferences', $this->storeReferences($record->focusReferences, $data->focusReferences));

            $record->basedOn()->associate($record->basedOnReferences()
                ->whereHas('type.coding', static fn (Builder $coding) => $coding->whereIn('code', ['activity', 'care_plan_activity']))
                ->first())->save();

            return $record;
        });
    }

    /**
     * Store the service request returned by eHealth, linking it to its author when they are synchronized, and finish
     * the submission whose result its status confirms.
     *
     * @param  ServiceRequestDetails  $details
     * @param  Person  $person
     * @return ServiceRequestRequest
     * @throws Throwable
     */
    public function sync(ServiceRequestDetails $details, Person $person): ServiceRequestRequest
    {
        return $this->storageTransaction(function () use ($details, $person): ServiceRequestRequest {
            $data = objectMapper()->map($details, ServiceRequestData::class);
            $record = $this->findOrNewLocked($data, $person);

            $this->save($data, $record->fill(['employee_id' => $this->requesterId($data)]));
            $this->reconcileSubmissionFromResource($record, $details->all());

            return $record->unsetRelations();
        });
    }

    /**
     * Store the change of the service request eHealth has processed. The details eHealth returned are stored as they are,
     * without them the service request gets the values the change was requested with. The local status refines only an
     * active service request, since any other status eHealth returned is final.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @param  ServiceRequestProcessedData  $data
     * @param  ServiceRequestDetails|null  $details
     * @return void
     * @throws Throwable
     */
    public function storeProcessed(
        ServiceRequestRequest $serviceRequest,
        ServiceRequestProcessedData $data,
        ?ServiceRequestDetails $details = null
    ): void {
        $this->storageTransaction(function () use ($serviceRequest, $data, $details): void {
            if ($details !== null) {
                $this->sync($details, $serviceRequest->person);
                $serviceRequest->refresh();
            } else {
                $this->storeRequested($serviceRequest, $data);
            }

            if ($data->localStatus !== null && $serviceRequest->status === ServiceRequestStatus::ACTIVE->value) {
                $this->saveStatus($serviceRequest, $data->localStatus);
            }
        });
    }

    /**
     * Store the values the change of the service request was requested with, leaving the other ones as they are.
     *
     * @param  ServiceRequestRequest  $serviceRequest
     * @param  ServiceRequestProcessedData  $data
     * @return void
     */
    protected function storeRequested(ServiceRequestRequest $serviceRequest, ServiceRequestProcessedData $data): void
    {
        $serviceRequest->fill(array_filter([
            'status' => $data->status,
            'clinical_status' => $data->status,
            'program_processing_status' => $data->programProcessingStatus,
            'explanatory_letter' => $data->explanatoryLetter,
            'program_id' => $data->program?->identifier->value,
        ]));

        if ($data->statusReason !== null) {
            $serviceRequest->statusReasonConcept()->associate(
                $this->syncCodeableConcept($serviceRequest, $data->statusReason, 'statusReasonConcept'),
            );
        }

        if ($data->program !== null) {
            $serviceRequest->programReference()->associate(
                $this->storeReference($serviceRequest->programReference, $data->program),
            );
        }

        $serviceRequest->save();
    }

    /**
     * Find the stored service request and lock it until the transaction ends, a new one of the patient when none is stored.
     *
     * @param  ServiceRequestData  $data
     * @param  Person  $person
     * @return ServiceRequestRequest
     * @throws InvalidArgumentException
     */
    protected function findOrNewLocked(ServiceRequestData $data, Person $person): ServiceRequestRequest
    {
        $record = $this->model->newQuery()->whereUuid($data->uuid)->lockForUpdate()->first()
            ?? new ServiceRequestRequest(['person_id' => $person->id]);
        $patientUuid = $data->subjectReference?->identifier->value ?? $person->uuid;

        if ($record->personId !== $person->id || $patientUuid !== $person->uuid) {
            throw new InvalidArgumentException(__('care-plan.document_context_unavailable'));
        }

        return $record;
    }

    /**
     * Local ID of the author of the service request, null when they are not synchronized.
     *
     * @param  ServiceRequestData  $data
     * @return int|null
     */
    protected function requesterId(ServiceRequestData $data): ?int
    {
        return $data->requesterEmployee === null
            ? null
            : Employee::whereUuid($data->requesterEmployee->identifier->value)->value('id');
    }

    /** Signing and editing lock the same referral until the write commits. */
    public function withLockedRequest(int $personId, int $serviceRequestId, Closure $edit): ?ServiceRequestRequest
    {
        return $this->storageTransaction(function () use ($personId, $serviceRequestId, $edit): ?ServiceRequestRequest {
            $serviceRequest = $this->model->newQuery()->forPerson($personId)->lockForUpdate()->findOrFail($serviceRequestId);
            $serviceRequest->loadMissing('person');

            return $edit($serviceRequest);
        });
    }

    /** Apply the partial update inside the lock held by withLockedRequest(). */
    public function saveRequest(
        ServiceRequestUpdateData $data,
        ServiceRequestRequest $serviceRequest,
        ObjectMapperInterface $mapper
    ): ServiceRequestRequest {
        $mapper->map($data, $serviceRequest);
        $this->syncPriority($serviceRequest, $data->priority);

        if (!$serviceRequest->save()) {
            throw new ClinicalStorageException(__('messages.database_error'));
        }

        return $serviceRequest;
    }

    /** A referral priority is a scalar code stored as the text of its own concept. */
    protected function syncPriority(ServiceRequestRequest $request, ?string $priority): void
    {
        if ($priority === null) {
            $request->priority()->dissociate();

            return;
        }

        $relation = $request->priority();
        if ($request->priorityId !== null && $relation->where('text', $priority)->whereDoesntHave('coding')->exists()) {
            return;
        }

        $relation->associate(MedicalEventsRepository::codeableConcept()->store(['text' => $priority]));
    }

    public function findByUuid(string $uuid): ?ServiceRequestRequest
    {
        return $this->model->newQuery()->where('uuid', $uuid)->first();
    }

    /**
     * Store the service request of the patient returned by eHealth. The one with an unfinished submission is left as it is.
     *
     * @param  ServiceRequestDetails  $details
     * @param  Person  $person
     * @return void
     * @throws Throwable
     */
    public function importPatientResource(ServiceRequestDetails $details, Person $person): void
    {
        $this->storageTransaction(function () use ($details, $person): void {
            $existing = $this->model->newQuery()->whereUuid($details->get('id'))->lockForUpdate()->first();
            if ($existing !== null && ($existing->personId !== $person->id || $this->hasPendingSubmission($existing))) {
                return;
            }
            $this->sync($details, $person);
        });
    }

    /**
     * Store the service request found in eHealth unless it is already stored.
     *
     * @param  ServiceRequestDetails  $details
     * @param  Employee  $employee
     * @param  int  $personId
     * @return void
     * @throws Throwable
     */
    public function storeExternalIfMissing(ServiceRequestDetails $details, Employee $employee, int $personId): void
    {
        $this->storageTransaction(function () use ($details, $employee, $personId): void {
            $existing = $this->findByUuid($details->get('id'));

            if ($existing === null) {
                $this->sync($details, Person::findOrFail($personId))->update(['division_id' => $employee->divisionId]);
            } elseif ($existing->personId !== $personId) {
                throw new InvalidArgumentException(__('care-plan.document_context_unavailable'));
            }
        });
    }

    /**
     * Store the service requests found in eHealth unless they are already stored.
     *
     * @param  list<array{referral: ServiceRequestDetails, employee: Employee}>  $referrals
     * @param  int  $personId
     * @return void
     * @throws Throwable
     */
    public function storeExternalManyIfMissing(array $referrals, int $personId): void
    {
        $this->storageTransaction(function () use ($referrals, $personId): void {
            foreach ($referrals as $item) {
                $this->storeExternalIfMissing($item['referral'], $item['employee'], $personId);
            }
        });
    }

    public function sumIssuedQuantityByActivity(string $activityUuid, array $excludedStatuses = MedicalEventsRequestStatuses::EXCLUDED_FROM_ISSUED_SUM, ?string $excludedUuid = null): float
    {
        return (float) $this->model->newQuery()
            ->whereHas('basedOn', fn ($q) => $q->where('value', $activityUuid))
            ->whereNotIn('status', $excludedStatuses)
            ->when($excludedUuid, fn ($query) => $query->where('uuid', '!=', $excludedUuid))
            ->sum('quantity');
    }

    public function findDraftByActivity(string $activityUuid): ?ServiceRequestRequest
    {
        return $this->model->newQuery()
            ->whereHas('basedOn', fn ($q) => $q->where('value', $activityUuid))
            ->whereIn('status', ['draft', 'DRAFT'])
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $procedure
     */
    public function procedureReferralLabel(array $procedure): string
    {
        $paperReferral = data_get($procedure, 'paperReferral.requisition');

        if (filled($paperReferral)) {
            return (string) $paperReferral;
        }

        $uuid = data_get($procedure, 'basedOn.identifier.value')
            ?: data_get($procedure, 'basedOn.0.identifier.value');

        if (blank($uuid)) {
            return '-';
        }

        $displayValue = data_get($procedure, 'basedOn.identifier.displayValue')
            ?: data_get($procedure, 'basedOn.0.identifier.displayValue');

        if (filled($displayValue) && $displayValue !== $uuid) {
            return (string) $displayValue;
        }

        $requestNumber = $this->model
            ->newQuery()
            ->where('uuid', $uuid)
            ->value('request_number');

        return $requestNumber ?: (string) $uuid;
    }

    /**
     * @param  array<string, mixed>  $encounter
     * @param  array<string, string>  $requestNumbersByUuid
     */
    public function encounterReferralLabel(array $encounter, array $requestNumbersByUuid = []): string
    {
        $paperReferral = data_get($encounter, 'paperReferral.requisition');

        if (filled($paperReferral)) {
            return (string) $paperReferral;
        }

        $uuid = $this->incomingReferralUuid($encounter);
        $displayValue = data_get($encounter, 'incomingReferral.displayValue')
            ?: data_get($encounter, 'incomingReferral.display_value');

        if (filled($displayValue) && (string) $displayValue !== (string) $uuid) {
            return (string) $displayValue;
        }

        if (filled($uuid) && isset($requestNumbersByUuid[$uuid]) && $requestNumbersByUuid[$uuid] !== '') {
            return $requestNumbersByUuid[$uuid];
        }

        if (filled($displayValue)) {
            return (string) $displayValue;
        }

        return $uuid ?? '-';
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $encounters
     * @return array<string, string>
     */
    public function requestNumbersForEncounters(iterable $encounters): array
    {
        $uuids = collect($encounters)
            ->map(fn (array $encounter): ?string => $this->incomingReferralUuid($encounter))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($uuids === []) {
            return [];
        }

        return $this->model
            ->newQuery()
            ->whereIn('uuid', $uuids)
            ->whereNotNull('request_number')
            ->pluck('request_number', 'uuid')
            ->all();
    }

    /** Resolve saved referral references for display without substituting UUIDs for missing requisitions. */
    public function requestNumbersByUuids(array $uuids): array
    {
        return $this->model->newQuery()->whereIn('uuid', $uuids)
            ->pluck('request_number', 'uuid')->all();
    }

    /**
     * @param  array<string, mixed>  $encounter
     */
    protected function incomingReferralUuid(array $encounter): ?string
    {
        $uuid = data_get($encounter, 'incomingReferral.identifier.value')
            ?: data_get($encounter, 'incomingReferral.value');

        return filled($uuid) ? (string) $uuid : null;
    }

    public function saveStatus(ServiceRequestRequest $record, string $status): void
    {
        $record->status = $status;
        $record->save();
    }

    public function hasPendingSubmission(ServiceRequestRequest $record): bool
    {
        return $record->ehealthLinks()->where('status', JobStatus::PENDING->value)->exists();
    }

    /**
     * Mark the service request as submitted before it is sent to eHealth.
     *
     * @param  ServiceRequestRequest  $record
     * @param  array  $changes
     * @param  string  $requiredScope
     * @param  array  $operationContext  Data the result of the submission is processed with
     * @return EhealthLink|null  Null when the previous submission is not finished yet
     * @throws Throwable
     */
    public function beginSubmission(
        ServiceRequestRequest $record,
        array $changes,
        string $requiredScope = 'service_request:write',
        array $operationContext = [],
    ): ?EhealthLink {
        return $this->storageTransaction(function () use ($record, $changes, $requiredScope, $operationContext): ?EhealthLink {
            $record = ServiceRequestRequest::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($this->hasPendingSubmission($record)) {
                return null;
            }

            return RemoteEHealthLinksProcessing::startSubmission($record, [
                'resource' => ['id' => $record->uuid, 'status' => $record->clinicalStatus], 'changes' => $changes,
                'requiredScope' => $requiredScope, 'operationContext' => $operationContext, 'legalEntityId' => legalEntity()->id,
            ]);
        });
    }
}
