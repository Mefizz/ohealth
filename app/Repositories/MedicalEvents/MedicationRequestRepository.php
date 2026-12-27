<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Dto\DosageInstruction\Model as DosageInstructionData;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Dto\Reference\Model as ReferenceData;
use App\Enums\Person\MedicationRequestStatus;
use App\Enums\ResourceType;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * @property MedicationRequestRequest $model
 */
class MedicationRequestRepository extends BaseRepository
{
    public function __construct(MedicationRequestRequest $model)
    {
        parent::__construct($model);
    }

    /**
     * Store a draft, a request or a prescription with its concepts, references, quantities, period and dosage.
     * The related records of a stored one are updated in place.
     *
     * @param  MedicationRequestData  $data
     * @param  MedicationRequestRequest  $record
     * @return MedicationRequestRequest
     * @throws Throwable
     */
    public function save(MedicationRequestData $data, MedicationRequestRequest $record): MedicationRequestRequest
    {
        return $this->storageTransaction(function () use ($data, $record): MedicationRequestRequest {
            objectMapper()->map($data, $record);

            $record->intent()->associate(Coding::firstOrCreate(['system' => self::REQUEST_INTENT_SYSTEM, 'code' => $data->intentCode]));
            $record->category()->associate($this->syncCodeableConcept($record, $data->categoryConcept, 'category'));
            $record->priority()->associate($data->priorityCode === null ? null : CodeableConcept::firstOrCreate(['text' => $data->priorityCode]));
            $record->quantityQuantity()->associate(Repository::quantity()->replaceComplete($record->quantityQuantity, ['value' => $data->medicationQty]));
            $record->containerQuantity()->associate(Repository::quantity()->replaceComplete($record->containerQuantity, $data->containerQuantity?->toArray()));
            $record->touch('details_synced_at');

            Repository::period()->sync($record, ['start' => $data->startedAt, 'end' => $data->endedAt], preservePrecision: true);
            $this->saveReferences($record, $data->references());
            $this->saveDosageInstructions($record, $data->dosageInstructions);

            return $record;
        });
    }

    /**
     * Store the prescription eHealth created from the signed request and link the request to it.
     *
     * @param  MedicationRequestData  $data
     * @param  MedicationRequestRequest  $request
     * @return MedicationRequestRequest
     * @throws Throwable
     */
    public function savePrescription(MedicationRequestData $data, MedicationRequestRequest $request): MedicationRequestRequest
    {
        return $this->storageTransaction(function () use ($data, $request): MedicationRequestRequest {
            $request->fill([
                'status' => MedicationRequestStatus::SIGNED->value,
                'ehealth_payload' => [...($request->ehealthPayload ?? []), 'active_id' => $data->uuid],
                'signed_prescription_pending' => false,
            ])->save();

            return $this->save($data, $this->model->newQuery()->firstOrNew(['uuid' => $data->uuid], [
                'person_id' => $request->personId,
                'employee_id' => $request->employeeId,
                'division_id' => $request->divisionId,
                'source' => MedicationRequestRequest::SOURCE_EHEALTH,
                'resource_type' => MedicationRequestRequest::TYPE_PRESCRIPTION,
            ]));
        });
    }

    /**
     * Store the prescriptions of the patient, or the requests to issue them, returned by eHealth.
     *
     * @param  list<MedicationRequestData>  $records
     * @param  Person  $person
     * @param  string  $resourceType  Type of the records, see the constants of MedicationRequestRequest
     * @return void
     * @throws Throwable
     */
    public function syncMany(array $records, Person $person, string $resourceType): void
    {
        $this->storageTransaction(function () use ($records, $person, $resourceType): void {
            foreach ($records as $data) {
                $this->sync($data->withPatient($person->uuid), $person, $resourceType);
            }
        });
    }

    /**
     * Store the record returned by eHealth, linking a prescription to its signed request and to its author when they are
     * stored. A request already linked to its prescription stays signed.
     *
     * @param  MedicationRequestData  $data
     * @param  Person  $person
     * @param  string  $resourceType
     * @return void
     * @throws Throwable
     */
    protected function sync(MedicationRequestData $data, Person $person, string $resourceType): void
    {
        if ($data->subject->identifier->value !== $person->uuid) {
            throw new InvalidArgumentException('The record belongs to another patient.');
        }

        $request = $resourceType === MedicationRequestRequest::TYPE_PRESCRIPTION ? $this->signedRequest($data, $person) : null;

        if ($request !== null) {
            $this->savePrescription($data, $request);

            return;
        }

        $record = $this->model->newQuery()->whereUuid($data->uuid)->lockForUpdate()->first()
            ?? $this->model->newInstance([
                'person_id' => $person->id,
                'source' => MedicationRequestRequest::SOURCE_EHEALTH,
                'resource_type' => $resourceType,
            ]);

        if ($record->personId !== $person->id || ($record->detailsSyncedAt !== null && $record->resourceType !== $resourceType)) {
            throw new InvalidArgumentException('The record is stored for another patient or as another type.');
        }

        if ($resourceType === MedicationRequestRequest::TYPE_REQUEST && $record->resourceType === $resourceType && $record->prescriptionUuid() !== null) {
            return;
        }

        $this->save($data, $record->fill([
            'resource_type' => $resourceType,
            'employee_id' => $record->employeeId ?? Employee::whereUuid($data->requester->identifier->value)->value('id'),
        ]));
    }

    /**
     * Request the prescription is created from: the one linked to it, or the only one with its number not linked yet.
     *
     * @param  MedicationRequestData  $data
     * @param  Person  $person
     * @return MedicationRequestRequest|null
     */
    protected function signedRequest(MedicationRequestData $data, Person $person): ?MedicationRequestRequest
    {
        $requests = $this->model->newQuery()->forPerson($person->id)->onlyRequests()->where('uuid', '!=', $data->uuid)->lockForUpdate();
        $linked = (clone $requests)->where('ehealth_payload->active_id', $data->uuid)->first();

        if ($linked !== null || $data->requestNumber === null) {
            return $linked;
        }

        $candidates = $requests->whereRequestNumber($data->requestNumber)->whereNull('ehealth_payload->active_id')->limit(2)->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    /**
     * Turn the request rejected in eHealth back into a local draft, which is sent as a new request.
     *
     * @param  MedicationRequestRequest  $request
     * @return MedicationRequestRequest
     */
    public function reopen(MedicationRequestRequest $request): MedicationRequestRequest
    {
        $request->fill([
            'uuid' => Str::uuid()->toString(),
            'status' => MedicationRequestStatus::DRAFT->value,
            'request_number' => null,
        ])->save();

        return $request;
    }

    /**
     * Delete the draft along with its related records.
     *
     * @param  MedicationRequestRequest  $request
     * @return void
     * @throws Throwable
     */
    public function delete(MedicationRequestRequest $request): void
    {
        $this->storageTransaction(function () use ($request): void {
            $references = $request->references()->with('type')->get();

            $request->dosageInstructions()->delete();
            $request->period()->delete();
            $request->references()->detach();
            $request->delete();
            $this->deleteReferences($references);
        });
    }

    /**
     * Store the references of the record by their fields, deleting the ones it no longer has.
     *
     * @param  MedicationRequestRequest  $record
     * @param  array<string, list<ReferenceData>>  $references
     * @return void
     */
    protected function saveReferences(MedicationRequestRequest $record, array $references): void
    {
        $stored = $record->references()->with('type.coding')->get();
        $kept = [];
        $record->based_on_id = null;
        $record->context_id = null;

        foreach ($references as $field => $fieldReferences) {
            $identifiers = $stored->filter(static fn(Identifier $identifier): bool => $identifier->pivot->field === $field)->values();

            foreach ($this->storeReferences($identifiers, $fieldReferences) as $position => $id) {
                $kept[$id] = ['field' => $field, 'position' => $position];

                if ($field === 'context') {
                    $record->context_id = $id;
                } elseif ($field === 'basedOn' && $fieldReferences[$position]->identifier->type->coding[0]->code === ResourceType::ACTIVITY->value) {
                    $record->based_on_id = $id;
                }
            }
        }

        $record->save();
        $record->references()->sync($kept);
        $this->deleteReferences($stored->reject(static fn(Identifier $identifier): bool => isset($kept[$identifier->id])));
        $record->unsetRelations();
    }

    /**
     * Store the dosage instructions of the record in their order, deleting the ones it no longer has.
     *
     * @param  MedicationRequestRequest  $record
     * @param  list<DosageInstructionData>  $instructions
     * @return void
     */
    protected function saveDosageInstructions(MedicationRequestRequest $record, array $instructions): void
    {
        foreach ($instructions as $position => $instruction) {
            $record->dosageInstructions()->updateOrCreate(['position' => $position], $instruction->attributes);
        }

        $record->dosageInstructions()->where('position', '>=', count($instructions))->delete();
    }

    /**
     * Patient-scoped MRR search with TV 3.9.4.1 basic filters (status + period).
     *
     * @param  array{
     *     status?: string|null,
     *     started_at_from?: string|null,
     *     started_at_to?: string|null,
     *     ended_at_from?: string|null,
     *     ended_at_to?: string|null
     * }  $filters
     * @return list<array<string, mixed>>
     */
    public function searchByPersonId(int $personId, array $filters = []): array
    {
        $query = $this->model
            ->newQuery()
            ->with(['dosageInstructions.doseRate', 'basedOn', 'context', 'category.coding'])
            ->where('person_id', $personId);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->whereRaw('LOWER(status) = ?', [strtolower($status)]);
        }

        if (!empty($filters['started_at_from'])) {
            $query->whereDate('started_at', '>=', $filters['started_at_from']);
        }
        if (!empty($filters['started_at_to'])) {
            $query->whereDate('started_at', '<=', $filters['started_at_to']);
        }
        if (!empty($filters['ended_at_from'])) {
            $query->whereDate('ended_at', '>=', $filters['ended_at_from']);
        }
        if (!empty($filters['ended_at_to'])) {
            $query->whereDate('ended_at', '<=', $filters['ended_at_to']);
        }

        $source = $filters['source'] ?? null;
        if ($source !== null) {
            $query->where('source', $source);
        }

        if (isset($filters['resource_type'])) {
            $query->where('resource_type', $filters['resource_type']);
        }
        if (!empty($filters['request_number'])) {
            $query->where('request_number', 'like', '%'.$filters['request_number'].'%');
        }

        $requests = $query
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->get();

        $activityUuids = $requests
            ->map(fn ($r) => $r->basedOn?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $carePlanIdsByActivityUuid = $activityUuids === []
            ? []
            : CarePlanActivity::query()
                ->whereIn('uuid', $activityUuids)
                ->get(['id', 'uuid', 'care_plan_id'])
                ->keyBy('uuid')
                ->all();

        $encounterUuids = $requests
            ->map(fn ($r) => $r->context?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $encounterIdsByUuid = $encounterUuids === []
            ? []
            : Encounter::query()
                ->whereIn('uuid', $encounterUuids)
                ->pluck('id', 'uuid')
                ->all();

        return $requests
            ->map(fn (MedicationRequestRequest $request): array => $this->toPatientRegistryRow(
                $request,
                $carePlanIdsByActivityUuid,
                $encounterIdsByUuid
            ))
            ->all();
    }

    /**
     * Flatten a local MRR into UI-ready fields for the patient eRx registry.
     *
     * @return array{
     *     id: int|null,
     *     uuid: string,
     *     requestNumber: string,
     *     status: string,
     *     statusLabel: string,
     *     statusBadge: string,
     *     medicationName: string,
     *     medicationQty: string,
     *     startedAt: string|null,
     *     endedAt: string|null,
     *     periodLabel: string,
     *     programName: string,
     *     categoryLabel: string,
     *     basisLabel: string,
     *     encounterId: int|null,
     *     activityId: int|null,
     *     carePlanId: int|null
     * }
     */
    public function toPatientRegistryRow(MedicationRequestRequest $request, array $carePlanIdsByActivityUuid = [], array $encounterIdsByUuid = []): array
    {
        $payload = is_array($request->ehealthPayload) ? $request->ehealthPayload : [];
        $status = strtolower((string) $request->status);
        $startedAt = $request->startedAt;
        $endedAt = $request->endedAt;
        $qty = $request->medicationQty;
        $qtyLabel = $qty !== null && $qty !== ''
            ? rtrim(rtrim(number_format((float) $qty, 10, '.', ''), '0'), '.')
            : '';

        $medicationName = (string) (
            data_get($payload, 'medication_info.medication_name')
            ?: data_get($payload, 'medication_name')
            ?: data_get($payload, 'medication.name')
            ?: ''
        );
        if ($medicationName === '' || preg_match('/^[0-9a-f-]{36}$/i', $medicationName) === 1) {
            $medicationName = 'Лікарський засіб';
        }

        $programName = (string) (
            data_get($payload, 'medical_program.name')
            ?: data_get($payload, 'medical_program_name')
            ?: ''
        );

        $categoryValue = $request->category?->text ?: $request->category?->coding->first()?->code ?: data_get($payload, 'category') ?: '';
        $category = strtolower((string) $categoryValue);
        $categoryLabel = match ($category) {
            'community' => 'Амбулаторно',
            'inpatient' => 'Стаціонар',
            default => $category !== '' ? $category : '—',
        };

        $activityUuid = $request->basedOn?->value;
        $encounterUuid = $request->context?->value;

        $activityData = $activityUuid ? ($carePlanIdsByActivityUuid[$activityUuid] ?? null) : null;
        $activityId = $activityData ? $activityData->id : null;
        $carePlanId = $activityData ? $activityData->carePlanId : null;

        $encounterId = $encounterUuid ? ($encounterIdsByUuid[$encounterUuid] ?? null) : null;

        $basisLabel = match (true) {
            $activityId !== null && $activityId > 0 => 'План лікування',
            $encounterId !== null && $encounterId > 0 => 'Взаємодія',
            default => '—',
        };

        $periodLabel = '—';
        if ($startedAt !== null && $endedAt !== null) {
            $periodLabel = $startedAt->format('d.m.Y').' — '.$endedAt->format('d.m.Y');
        } elseif ($startedAt !== null) {
            $periodLabel = 'з '.$startedAt->format('d.m.Y');
        }

        return [
            'id' => $request->id,
            'uuid' => (string) $request->uuid,
            'requestNumber' => (string) ($request->requestNumber ?: $request->uuid),
            'status' => (string) $request->status,
            'statusLabel' => $this->statusLabel($status),
            'statusBadge' => $this->statusBadge($status),
            'medicationName' => $medicationName,
            'medicationQty' => $qtyLabel !== '' ? $qtyLabel : '—',
            'startedAt' => $startedAt?->toDateString(),
            'endedAt' => $endedAt?->toDateString(),
            'periodLabel' => $periodLabel,
            'programName' => $programName !== '' ? $programName : '—',
            'categoryLabel' => $categoryLabel,
            'basisLabel' => $basisLabel,
            'encounterId' => $encounterId,
            'activityId' => $activityId,
            'carePlanId' => $carePlanId,
        ];
    }

    protected function statusLabel(string $status): string
    {
        return MedicationRequestStatus::labelFor($status);
    }

    protected function statusBadge(string $status): string
    {
        return MedicationRequestStatus::colorFor($status);
    }

    public function findByUuid(string $uuid): ?MedicationRequestRequest
    {
        return $this->model->newQuery()->where('uuid', $uuid)->first();
    }

    /** Persist ESOZ acknowledgement independently of the subsequent detail import. */
    public function recordSigned(MedicationRequestRequest $request, array $prescription): void
    {
        if (!Str::isUuid($prescription['id'] ?? '') || $prescription['id'] === $request->uuid) {
            throw new InvalidArgumentException('A signed prescription must have its own MR identity.');
        }
        $this->storageTransaction(function () use ($request, $prescription): void {
            $locked = $this->model->newQuery()->whereKey($request->id)->wherePersonId($request->personId)->lockForUpdate()->firstOrFail();
            $payload = $locked->ehealthPayload ?? [];
            if (isset($payload['active_id']) && $payload['active_id'] !== $prescription['id']) {
                throw new InvalidArgumentException('The signed request is already linked to another prescription.');
            }
            $payload['active_id'] = $prescription['id'];
            $locked->forceFill(['status' => MedicationRequestStatus::SIGNED->value, 'ehealthPayload' => $payload, 'signedPrescriptionPending' => true])->save();
        });
        $request->refresh();
    }

    /** Prefer the linked MR's current status and quantity over its signed MRR. */
    protected function quantityRecords(string $activityUuid): \Illuminate\Database\Eloquent\Builder
    {
        return $this->model->newQuery()->whereHas('basedOn', fn ($query) => $query->whereValue($activityUuid))
            ->where(function ($query) use ($activityUuid): void {
                $query->where('resource_type', MedicationRequestRequest::TYPE_PRESCRIPTION)
                    ->orWhereNotExists(function ($prescription) use ($activityUuid): void {
                        $prescription->selectRaw('1')->from('medication_request_requests as prescription')
                            ->join('identifiers as basis', 'basis.id', '=', 'prescription.based_on_id')
                            ->whereRaw("medication_request_requests.ehealth_payload->>'active_id' = prescription.uuid::text")
                            ->whereColumn('prescription.person_id', 'medication_request_requests.person_id')
                            ->where('prescription.resource_type', MedicationRequestRequest::TYPE_PRESCRIPTION)
                            ->where('basis.value', $activityUuid);
                    });
            });
    }

    /** Hide a signed request only when its actual prescription is stored for the same patient and activity. */
    public function carePlanDocumentsForDisplay(\Illuminate\Database\Eloquent\Collection $records): \Illuminate\Database\Eloquent\Collection
    {
        $prescriptions = $records->filter(fn (MedicationRequestRequest $record): bool => $record->resourceType === MedicationRequestRequest::TYPE_PRESCRIPTION)->keyBy('uuid');

        return $records->reject(function (MedicationRequestRequest $record) use ($prescriptions): bool {
            if ($record->resourceType !== MedicationRequestRequest::TYPE_REQUEST) {
                return false;
            }
            $prescription = $prescriptions->get(data_get($record->ehealthPayload, 'active_id'));

            return $prescription !== null
                && (int) $prescription->personId === (int) $record->personId
                && $prescription->basedOn?->value === $record->basedOn?->value;
        })->values();
    }

    /**
     * Search locally-stored eHealth-sourced MedicationRequests for a patient
     * (these are the signed prescriptions, as opposed to request-requests which are drafts).
     *
     * @param  int  $personId
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    public function searchEHealthPrescriptionsByPersonId(int $personId, array $filters = []): array
    {
        return $this->searchByPersonId($personId, array_merge($filters, [
            'resource_type' => MedicationRequestRequest::TYPE_PRESCRIPTION,
        ]));
    }

    public function issuedCarePlanQuantity(string $activityUuid, array $excludedStatuses = MedicalEventsRequestStatuses::EXCLUDED_FROM_ISSUED_SUM, ?string $exceptUuid = null): float
    {
        $query = $this->quantityRecords($activityUuid)->whereNotIn('status', $excludedStatuses);
        if ($exceptUuid !== null) {
            $query->where('uuid', '!=', $exceptUuid);
        }

        return (float) $query->sum('medication_qty');
    }

    public function saveStatus(MedicationRequestRequest $record, string $status): void
    {
        $record->status = $status;
        $record->save();
    }
}
