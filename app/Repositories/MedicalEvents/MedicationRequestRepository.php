<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

use App\Dto\DosageInstruction\Model as DosageInstructionData;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Dto\Reference\Model as ReferenceData;
use App\Enums\Person\MedicationRequestStatus;
use App\Enums\ResourceType;
use App\Models\CarePlanActivity;
use App\Models\Division;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Concerns\ResolvesRequestFhirRefs;
use App\Services\MedicalEvents\Mappers\MedicationRequestMapper;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * @property MedicationRequestRequest $model
 */
class MedicationRequestRepository extends BaseRepository
{
    use ResolvesRequestFhirRefs;

    public function __construct(MedicationRequestRequest $model)
    {
        parent::__construct($model);
    }

    /**
     * Create medication request request in DB for patient with related dosage instructions.
     *
     * @param  array  $data
     * @param  int  $personId
     * @return int
     * @throws Throwable
     */
    private const REFERENCE_FIELDS = ['subject', 'requester', 'division', 'medicationReference', 'program', 'context', 'priorPrescription', 'basedOn', 'managingOrganization', 'blockedByLegalEntity'];

    public function store(array $data, int $personId): int
    {
        $existing = $this->findByUuid($data['uuid'] ?? $data['id']);
        if ($existing !== null && (int) $existing->personId !== $personId) {
            throw new InvalidArgumentException('The medication record belongs to another patient.');
        }
        $person = Person::findOrFail($personId);
        $employee = isset($data['employee_id']) ? Employee::findOrFail($data['employee_id']) : null;
        $division = isset($data['division_id']) ? Division::findOrFail($data['division_id']) : null;
        $original = $existing?->detailsSyncedAt !== null ? $this->getResource($existing) : [];
        $options = [
            'resource' => $original,
            'person_uuid' => $person->uuid,
            'employee_uuid' => $employee?->uuid,
            'division_uuid' => $division?->uuid,
        ];
        if (array_key_exists('care_plan_uuid', $data)) {
            $options['carePlanUuid'] = $data['care_plan_uuid'];
        }
        $resource = (new MedicationRequestMapper())->toFhir($data, $options);

        return $this->storeResource(
            $resource,
            $personId,
            $data['employee_id'] ?? null,
            $data['division_id'] ?? null,
            $data['source'] ?? MedicationRequestRequest::SOURCE_LOCAL,
            MedicationRequestRequest::TYPE_REQUEST,
            $data['ehealth_payload'] ?? null
        )->id;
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
        $requests = $this->model->newQuery()->forPerson($person->id)->onlyRequests()->lockForUpdate();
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
     * Delete identifiers no record refers to along with their types.
     *
     * @param  Collection<int, Identifier>  $references
     * @return void
     */
    protected function deleteReferences(Collection $references): void
    {
        foreach ($references as $reference) {
            foreach ($reference->type as $concept) {
                Repository::codeableConcept()->delete($concept);
            }

            $reference->delete();
        }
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

    public function assertFhirStorageReady(bool $beforeSubmission = false): void
    {
        $this->assertStorageSchema([
            'medication_request_requests' => ['details_synced_at', 'signed_prescription_pending', 'authored_on', 'quantity_id', 'container_quantity_id', 'dispense_valid_from', 'dispense_valid_to', 'rejected_at', 'rejected_by_uuid', 'blocked_to', 'reject_reason', 'reject_reason_code', 'block_reason', 'block_reason_code'],
            'medication_request_references' => ['medication_request_id', 'identifier_id', 'field', 'position'],
            'dosage_instructions' => ['position', 'additional_instruction', 'as_needed_codeable_concept', 'site'],
            'periods' => ['start_precision', 'end_precision', 'start_timezone', 'end_timezone'],
        ], $beforeSubmission ? 'clinical-storage.submission_update_required' : 'clinical-storage.update_required');
    }

    /** Store a complete profile. */
    public function storeResource(
        array $resource,
        int $personId,
        ?int $employeeId = null,
        ?int $divisionId = null,
        string $source = MedicationRequestRequest::SOURCE_EHEALTH,
        string $resourceType = MedicationRequestRequest::TYPE_REQUEST,
        ?array $native = null
    ): MedicationRequestRequest {
        $this->assertResource($resource, $personId, $resourceType);

        return $this->storageTransaction(function () use ($resource, $personId, $employeeId, $divisionId, $source, $resourceType, $native): MedicationRequestRequest {
            $request = $this->model->newQuery()->whereUuid($resource['id'])->lockForUpdate()->first();
            if ($request !== null && ((int) $request->personId !== $personId || $request->resourceType !== $resourceType)) {
                throw new InvalidArgumentException('Medication identity or resource type does not match.');
            }
            $canonical = $request?->detailsSyncedAt !== null;
            $request ??= $this->model->newInstance();
            $existingReferences = $canonical ? $request->references()->with('type.coding')->get() : collect();
            $referenceIds = [];
            $activityId = null;
            $contextId = null;
            foreach (self::REFERENCE_FIELDS as $field) {
                $values = $field === 'basedOn' ? ($resource[$field] ?? []) : (isset($resource[$field]) ? [$resource[$field]] : []);
                $existing = $existingReferences->filter(fn ($reference) => $reference->pivot->field === $field)->values();
                foreach (array_values($values) as $position => $value) {
                    $reference = Repository::identifier()->update($existing->get($position) ?? Repository::identifier()->store($value['identifier']['value']), $value);
                    $referenceIds[$reference->id] = ['field' => $field, 'position' => $position];
                    if ($field === 'context') {
                        $contextId = $reference->id;
                    }
                    if ($field === 'basedOn' && (new MedicationRequestMapper())->referenceType($value) === 'activity') {
                        $activityId = $reference->id;
                    }
                }
            }
            $category = isset($resource['category'])
                ? $this->syncCodeableConcept($canonical ? $request : null, $resource['category'], 'category') : null;
            $request->forceFill([
                'uuid' => $resource['id'], 'personId' => $personId,
                'employeeId' => $employeeId ?? $request->employeeId, 'divisionId' => $divisionId ?? $request->divisionId,
                'status' => $resource['status'], 'requestNumber' => $resource['requestNumber'] ?? null,
                'medicationId' => data_get($resource, 'medicationReference.identifier.value'),
                'medicationQty' => data_get($resource, 'quantity.value'),
                'medicationProgramId' => data_get($resource, 'program.identifier.value'),
                'startedAt' => data_get($resource, 'period.start'), 'endedAt' => data_get($resource, 'period.end'),
                'intentId' => isset($resource['intent']) ? Coding::firstOrCreate(['system' => self::REQUEST_INTENT_SYSTEM, 'code' => $resource['intent']])->id : null,
                'priorityId' => isset($resource['priority']) ? \App\Models\MedicalEvents\Sql\CodeableConcept::firstOrCreate(['text' => $resource['priority']])->id : null,
                'categoryId' => $category?->id, 'basedOnId' => $activityId, 'contextId' => $contextId,
                'note' => $resource['note'] ?? null,
                'containerDosage' => is_string($resource['containerDosage'] ?? null) ? $resource['containerDosage'] : null,
                'informWith' => \App\Services\MedicalEvents\InformWith::authMethodId($resource['informWith'] ?? null),
                'source' => $request->exists ? $request->source : $source, 'resourceType' => $resourceType,
                'detailsSyncedAt' => now(),
                'authoredOn' => $resource['createdAt'] ?? null,
                'dispenseValidFrom' => $resource['dispenseValidFrom'] ?? null,
                'dispenseValidTo' => $resource['dispenseValidTo'] ?? null,
                'rejectedAt' => $resource['rejectedAt'] ?? null,
                'rejectedByUuid' => $resource['rejectedBy'] ?? null,
                'blockedTo' => $resource['blockedTo'] ?? null,
                'rejectReason' => $resource['rejectReason'] ?? null,
                'rejectReasonCode' => $resource['rejectReasonCode'] ?? null,
                'blockReason' => $resource['blockReason'] ?? null,
                'blockReasonCode' => $resource['blockReasonCode'] ?? null,
                'quantityId' => Repository::quantity()->replaceComplete($canonical ? $request->quantityQuantity : null, $resource['quantity'] ?? null)?->id,
                'containerQuantityId' => Repository::quantity()->replaceComplete($canonical ? $request->containerQuantity : null, is_array($resource['containerDosage'] ?? null) ? $resource['containerDosage'] : null)?->id,
            ]);
            if ($native !== null) {
                $request->ehealthPayload = $native;
            }
            $request->save();
            Repository::period()->sync($request, $resource['period'] ?? null, preservePrecision: true);
            $request->references()->sync($referenceIds);
            foreach ($existingReferences as $reference) {
                if (!array_key_exists($reference->id, $referenceIds)) {
                    foreach ($reference->type as $concept) {
                        Repository::codeableConcept()->delete($concept);
                    }
                    $reference->delete();
                }
            }
            $existingDosages = $request->dosageInstructions()->orderBy('position')->orderBy('id')->get();
            $kept = [];
            foreach (array_values($resource['dosageInstruction'] ?? []) as $position => $dosage) {
                $row = $existingDosages->get($position) ?? $request->dosageInstructions()->make();
                $attributes = ['position' => $position];
                foreach (['sequence', 'text', 'patientInstruction', 'additionalInstruction', 'timing', 'asNeededBoolean', 'asNeededCodeableConcept', 'site', 'route', 'method', 'doseAndRate', 'maxDosePerAdministration', 'maxDosePerPeriod', 'maxDosePerLifetime'] as $field) {
                    $attributes[Str::snake($field)] = $dosage[$field] ?? ($field === 'asNeededBoolean' ? false : null);
                }
                $row->fill($attributes)->save();
                $kept[] = $row->id;
            }
            $request->dosageInstructions()->whereNotIn('id', $kept)->delete();

            return $request->unsetRelations();
        });
    }

    public function getResource(MedicationRequestRequest|int $request): array
    {
        $request = is_int($request) ? $this->model->newQuery()->findOrFail($request) : $request;
        if ($request->detailsSyncedAt === null) {
            throw new InvalidArgumentException('Medication record requires full detail import before clinical use.');
        }
        $request->load(['references.type.coding', 'dosageInstructions', 'intent', 'category.coding', 'priority', 'quantityQuantity', 'containerQuantity', 'period']);
        $resource = ['id' => $request->uuid, 'status' => $request->status];
        foreach (['requestNumber' => $request->requestNumber, 'intent' => $request->intent?->code, 'priority' => $request->priority?->text, 'note' => $request->note] as $field => $value) {
            if ($value !== null) {
                $resource[$field] = $value;
            }
        }
        if ($request->rejectedByUuid !== null) {
            $resource['rejectedBy'] = $request->rejectedByUuid;
        }
        if ($request->authoredOn !== null) {
            $resource['createdAt'] = $request->authoredOn;
        }
        foreach (['dispenseValidFrom', 'dispenseValidTo', 'rejectedAt', 'blockedTo', 'rejectReason', 'rejectReasonCode', 'blockReason', 'blockReasonCode'] as $field) {
            if ($request->{$field} !== null) {
                $resource[$field] = in_array($field, ['rejectedAt', 'blockedTo'], true)
                    ? \Carbon\CarbonImmutable::parse($request->{$field}, 'UTC')->utc()->toIso8601ZuluString()
                    : $request->{$field};
            }
        }
        if ($request->informWith !== null) {
            $resource['informWith'] = ['authMethodId' => $request->informWith];
        }
        if ($request->category !== null) {
            $resource['category'] = Repository::codeableConcept()->toResource($request->category);
        }
        if ($request->quantityQuantity !== null) {
            $resource['quantity'] = Repository::quantity()->toResource($request->quantityQuantity);
        }
        if ($request->containerQuantity !== null) {
            $resource['containerDosage'] = Repository::quantity()->toResource($request->containerQuantity);
        } elseif ($request->containerDosage !== null) {
            $resource['containerDosage'] = $request->containerDosage;
        }
        if ($request->period !== null) {
            $resource['period'] = array_filter(Repository::period()->toResource($request->period, preservePrecision: true), static fn ($value) => $value !== null);
        }
        $resource['basedOn'] = [];
        foreach ($request->references as $reference) {
            $value = Repository::identifier()->toReference($reference);
            $field = $reference->pivot->field;
            if ($field === 'basedOn') {
                $resource[$field][] = $value;
            } else {
                $resource[$field] = $value;
            }
        }
        $resource['dosageInstruction'] = $request->dosageInstructions->sortBy('position')->map(static function ($row): array {
            $dosage = [];
            foreach (['sequence', 'text', 'patientInstruction', 'additionalInstruction', 'timing', 'asNeededBoolean', 'asNeededCodeableConcept', 'site', 'route', 'method', 'doseAndRate', 'maxDosePerAdministration', 'maxDosePerPeriod', 'maxDosePerLifetime'] as $field) {
                if ($row->{$field} !== null && !($field === 'asNeededBoolean' && $row->asNeededCodeableConcept !== null)) {
                    $dosage[$field] = $row->{$field};
                }
            }

            return $dosage;
        })->values()->all();

        return $resource;
    }

    public function importDetails(array $native, int $personId, string $resourceType): MedicationRequestRequest
    {
        if (!isset($native['person']['id']) && !isset($native['person_id'])) {
            throw new InvalidArgumentException('A list summary cannot be imported as complete medication details.');
        }
        if (!isset($native['dosage_instruction']) || (!isset($native['medication_id']) && !isset($native['medication_info']['medication_id']))) {
            throw new InvalidArgumentException('Complete medication details require medication and dosage_instruction.');
        }

        return $this->storeResource(
            (new MedicationRequestMapper())->fromEHealth($native),
            $personId,
            source: MedicationRequestRequest::SOURCE_EHEALTH,
            resourceType: $resourceType,
            native: $native
        );
    }

    /** Read-only preflight. Registered records are reimported, never guessed from legacy projections. */
    public function preflight(int $personId): array
    {
        Person::findOrFail($personId);

        return $this->model->newQuery()->wherePersonId($personId)->orderBy('id')->get(['id', 'uuid', 'resource_type', 'details_synced_at'])
            ->map(fn ($record) => ['localId' => $record->id, 'uuid' => $record->uuid, 'resourceType' => $record->resourceType,
                'action' => $record->detailsSyncedAt !== null ? 'ready' : 'importFullDetails'])->all();
    }

    private function assertResource(array $resource, int $personId, string $resourceType): void
    {
        if (!Str::isUuid($resource['id'] ?? '') || empty($resource['status'])) {
            throw new InvalidArgumentException('A complete medication resource requires id and status.');
        }
        if (!in_array($resourceType, [MedicationRequestRequest::TYPE_REQUEST, MedicationRequestRequest::TYPE_PRESCRIPTION], true)) {
            throw new InvalidArgumentException('Unknown medication resource type.');
        }
        $person = Person::findOrFail($personId);
        $subject = data_get($resource, 'subject.identifier.value');
        if ($subject !== null && $subject !== $person->uuid) {
            throw new InvalidArgumentException('Medication subject does not match its patient context.');
        }
        if (isset($resource['quantity']['value'])) {
            $value = $resource['quantity']['value'];
            if (!is_numeric($value) || !is_finite((float) $value)) {
                throw new InvalidArgumentException('Medication quantity must be finite.');
            }
            $numeric = is_float($value) ? json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) : (string) $value;
            $quantity = BigDecimal::of($numeric);
            if (!$quantity->isEqualTo(json_encode((float) $value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR))) {
                throw new InvalidArgumentException('Medication quantity cannot round-trip through the JSON numeric contract.');
            }
            if (!$quantity->isEqualTo($quantity->toScale(10, RoundingMode::Down)) || $quantity->abs()->isGreaterThanOrEqualTo('100000000000000')) {
                throw new InvalidArgumentException('Medication quantity exceeds decimal(24,10) storage precision.');
            }
        }
    }

    /**
     * Get medication request requests data that is related to the person.
     *
     * @param  int  $personId
     * @return array
     */
    public function getByPersonId(int $personId): array
    {
        return $this->model
            ->with(['dosageInstructions.doseRate'])
            ->where('person_id', $personId)
            ->get()
            ->toArray();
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

    private function statusLabel(string $status): string
    {
        return MedicationRequestStatus::labelFor($status);
    }

    private function statusBadge(string $status): string
    {
        return MedicationRequestStatus::colorFor($status);
    }

    public function findByUuid(string $uuid): ?MedicationRequestRequest
    {
        return $this->model->newQuery()->where('uuid', $uuid)->first();
    }

    public function personUuid(int $personId): string
    {
        return (string) Person::findOrFail($personId)->uuid;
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

    public function occupiedQuantity(string $activityUuid, ?string $exceptUuid = null): float
    {
        return (float) $this->quantityRecords($activityUuid)
            ->when($exceptUuid, fn ($query) => $query->where('uuid', '!=', $exceptUuid))
            ->whereNotIn('status', \App\Services\MedicalEvents\ActivityRemainingQuantityGuard::occupyingStatusesExcluded())
            ->sum('medication_qty');
    }

    public function sumIssuedQuantityByActivity(string $activityUuid): float
    {
        return (float) $this->quantityRecords($activityUuid)
            ->where('status', '!=', MedicationRequestStatus::ENTERED_IN_ERROR->value)
            ->sum('medication_qty');
    }

    /** Prefer the linked MR's current status and quantity over its signed MRR. */
    private function quantityRecords(string $activityUuid): \Illuminate\Database\Eloquent\Builder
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
