<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Quantity;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Carbon\CarbonImmutable;

/**
 * Service requests stored the way the ones received from eHealth are, and read back with the fields of the eHealth API.
 */
trait StoresServiceRequests
{
    use BuildsServiceRequestResponses;

    /**
     * Store a service request described by plain fields. One based on an activity takes the program of the activity.
     *
     * @param  array<string, mixed>  $data
     * @param  int  $personId
     * @param  array<string, string|null>  $uuids  UUIDs of the patient, encounter, employee and legal entity
     * @return ServiceRequestRequest
     */
    protected function storeServiceRequest(array $data, int $personId, array $uuids): ServiceRequestRequest
    {
        $activity = CarePlanActivity::whereUuid($data['based_on_uuid'] ?? null)->first();
        $carePlanUuid = $data['care_plan_uuid'] ?? $activity?->carePlan->uuid;
        $quantity = $data['quantity'] ?? null;
        $informWith = $data['inform_with'] ?? null;
        $references = [
            'code' => [$data['service_type'] ?? 'service', $data['service_id']],
            'program' => ['medical_program', $data['program_id'] ?? $activity?->programUuid()],
            'context' => ['encounter', $data['context_uuid'] ?? ($uuids['encounter_uuid'] ?? null)],
            'subject' => ['patient', $uuids['person_uuid'] ?? null],
            'requesterEmployee' => ['employee', $uuids['employee_uuid'] ?? null],
            'requesterLegalEntity' => ['legal_entity', $uuids['legal_entity_uuid'] ?? null],
        ];
        $basis = ['care_plan' => $carePlanUuid, 'activity' => $data['based_on_uuid'] ?? null];
        $resource = [
            'id' => $data['uuid'],
            'status' => $data['status'],
            'intent' => $data['intent'] ?? 'order',
            'priority' => $data['priority'] ?? null,
            'requisition' => $data['request_number'] ?? null,
            'note' => $data['note'] ?? null,
            'patientInstruction' => $data['patient_instruction'] ?? null,
            'informWith' => $informWith === null ? null : ['authMethodId' => $informWith],
            'category' => ['coding' => [['system' => 'eHealth/SNOMED/service_request_categories', 'code' => $data['category']]]],
            'quantity' => $quantity === null ? null : ['value' => $quantity, 'system' => 'SERVICE_UNIT', 'code' => 'PIECE'],
            'occurrencePeriod' => array_map(
                static fn(string $date): string => CarbonImmutable::parse($date, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s.u\Z'),
                array_filter(['start' => $data['started_at'] ?? null, 'end' => $data['ended_at'] ?? null]),
            ),
            'basedOn' => array_map($this->resourceReference(...), array_keys(array_filter($basis)), array_values(array_filter($basis))),
            ...array_map(fn(array $reference): ?array => $reference[1] === null ? null : $this->resourceReference(...$reference), $references),
        ];

        return $this->storeServiceRequestResource(array_filter($resource, static fn(mixed $value): bool => $value !== null && $value !== []), $personId);
    }

    /**
     * Store a service request given with the fields of the eHealth API.
     *
     * @param  array<string, mixed>  $resource
     * @param  int  $personId
     * @return ServiceRequestRequest
     */
    protected function storeServiceRequestResource(array $resource, int $personId): ServiceRequestRequest
    {
        return Repository::serviceRequest()->sync($this->serviceRequestDetails($resource), Person::findOrFail($personId));
    }

    /**
     * Stored service request with the fields of the eHealth API.
     *
     * @param  ServiceRequestRequest  $record
     * @return array<string, mixed>
     */
    protected function serviceRequestResource(ServiceRequestRequest $record): array
    {
        $reference = static fn(?Identifier $identifier): ?array => $identifier === null ? null : Repository::identifier()->toReference($identifier);
        $quantity = static fn(?Quantity $quantity): ?array => $quantity === null ? null : array_filter(
            $quantity->only(['value', 'system', 'code', 'unit', 'comparator']),
            static fn(mixed $value): bool => $value !== null,
        );
        $concept = static fn(mixed $concept): ?array => $concept === null ? null : Repository::codeableConcept()->toResource($concept);
        $collections = [
            'basedOn' => 'basedOnReferences',
            'supportingInfo' => 'supportingInfoReferences',
            'reasonReference' => 'reasonReferences',
            'permittedResources' => 'permittedReferences',
            'specimens' => 'specimenReferences',
            'focus' => 'focusReferences',
        ];

        $references = ['codeReference', 'programReference', 'context', 'requesterEmployee', 'requesterLegalEntity', 'subjectReference', 'performer', 'locationReference'];
        $record = ServiceRequestRequest::with([
            ...array_map(static fn(string $relation): string => $relation . '.type.coding', [...$references, ...array_values($collections)]),
            'category.coding',
            'performerType.coding',
            'statusReasonConcept.coding',
        ])->findOrFail($record->id);

        return [
            ...array_filter([
                'id' => $record->uuid,
                'status' => $record->clinicalStatus,
                'requisition' => $record->requestNumber,
                'note' => $record->note,
                'patientInstruction' => $record->patientInstruction,
                'programProcessingStatus' => $record->programProcessingStatus,
                'explanatoryLetter' => $record->explanatoryLetter,
                'intent' => $record->intent?->code,
                'priority' => $record->priority?->text,
                'code' => $reference($record->codeReference),
                'program' => $reference($record->programReference),
                'context' => $reference($record->context),
                'requesterEmployee' => $reference($record->requesterEmployee),
                'requesterLegalEntity' => $reference($record->requesterLegalEntity),
                'subject' => $reference($record->subjectReference),
                'performer' => $reference($record->performer),
                'locationReference' => $reference($record->locationReference),
                'category' => $concept($record->category),
                'performerType' => $concept($record->performerType),
                'statusReason' => $concept($record->statusReasonConcept),
                'quantity' => $quantity($record->quantityQuantity),
                'remainingQuantity' => $quantity($record->remainingQuantity),
                'occurrencePeriod' => $record->occurrencePeriod === null
                    ? null
                    : array_filter(Repository::period()->toResource($record->occurrencePeriod)),
                'occurrenceDateTime' => $record->occurrenceDateTime === null
                    ? null
                    : CarbonImmutable::parse($record->getRawOriginal('occurrence_date_time'), 'UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'informWith' => $record->informWith === null ? null : ['authMethodId' => $record->informWith],
                'authoredOn' => $record->authoredOn === null
                    ? null
                    : CarbonImmutable::parse($record->authoredOn, 'UTC')->utc()->toIso8601ZuluString(),
            ], static fn(mixed $value): bool => $value !== null),
            ...array_map(static fn(string $relation): array => $record->{$relation}->map($reference)->all(), $collections),
        ];
    }

    /**
     * Reference to a resource with the fields of the eHealth API.
     *
     * @param  string  $type
     * @param  string  $uuid
     * @return array<string, mixed>
     */
    protected function resourceReference(string $type, string $uuid): array
    {
        return ['identifier' => ['type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $type]]], 'value' => $uuid]];
    }
}
