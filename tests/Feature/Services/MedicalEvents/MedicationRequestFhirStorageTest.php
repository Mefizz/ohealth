<?php

declare(strict_types=1);

namespace Tests\Feature\Services\MedicalEvents;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\TestCase;

class MedicationRequestFhirStorageTest extends TestCase
{
    use BuildsMedicationRequestResponses;
    use DatabaseTransactions;

    protected Person $person;

    protected array $resource;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resource = $this->medicationRequestResource();
        $this->person = Person::create(['uuid' => $this->resource['person']['id'], 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
    }

    public function test_details_are_stored_with_their_references_and_dosage(): void
    {
        $record = $this->store([
            'created_at' => '2026-10-27T09:14:13Z',
            'dispense_valid_from' => '2026-10-27',
            'dispense_valid_to' => '2026-11-27',
            'rejected_at' => '2026-10-27T10:14:13Z',
            'reject_reason' => 'Synthetic reason',
            'reject_reason_code' => 'TEST',
        ]);

        $this->assertDatabaseHas('medication_request_requests', [
            'id' => $record->id,
            'status' => 'new',
            'medication_id' => $this->resource['medication_info']['medication_id'],
            'dispense_valid_from' => '2026-10-27',
            'dispense_valid_to' => '2026-11-27',
            'reject_reason' => 'Synthetic reason',
            'reject_reason_code' => 'TEST',
            'note' => 'Synthetic clinical note',
        ]);
        $this->assertSame('0.1234567890', $record->medicationQty);
        $this->assertSame('order', $record->intent->code);
        $this->assertSame('community', $record->category->coding->sole()->code);
        $this->assertSame($this->resource['context']['identifier']['value'], $record->context->value);
        $this->assertSame($this->resource['based_on'][1]['identifier']['value'], $record->basedOn->value);

        $references = $record->references->groupBy(static fn($reference): string => $reference->pivot->field)
            ->map(static fn($field): array => $field->sortBy('pivot.position')->pluck('value')->all());
        $this->assertSame([$this->person->uuid], $references['subject']);
        $this->assertSame([$this->resource['employee']['id']], $references['requester']);
        $this->assertSame([$this->resource['division']['id']], $references['division']);
        $this->assertSame(array_column(array_column($this->resource['based_on'], 'identifier'), 'value'), $references['basedOn']);

        $dosage = $record->dosageInstructions->sole();
        $source = $this->resource['dosage_instruction'][0];
        $this->assertSame($source['patient_instruction'], $dosage->patientInstruction);
        $this->assertSame('26643006', $dosage->route['coding'][0]['code']);
        $this->assertSame($source['timing']['repeat']['bounds_period'], $dosage->timing['repeat']['boundsPeriod']);
        $this->assertSame(0, $dosage->doseAndRate[0]['doseRange']['low']['value']);
        $this->assertSame(10.5, $dosage->maxDosePerLifetime['value']);
    }

    public function test_stored_record_is_updated_in_place(): void
    {
        $record = $this->store();
        $dosageId = $record->dosageInstructions->sole()->id;
        $referenceIds = $record->references->modelKeys();

        $updated = $this->store(['note' => 'Updated note']);

        $this->assertSame($record->id, $updated->id);
        $this->assertSame('Updated note', $updated->note);
        $this->assertSame($dosageId, $updated->dosageInstructions->sole()->id);
        $this->assertEqualsCanonicalizing($referenceIds, $updated->references->modelKeys());
    }

    public function test_removed_instructions_and_references_are_deleted_and_the_order_is_kept(): void
    {
        $first = $this->resource['dosage_instruction'][0];
        $record = $this->store(['dosage_instruction' => [$first, [...$first, 'sequence' => 2, 'text' => 'second']]]);
        $this->assertSame([$first['text'], 'second'], $record->dosageInstructions()->orderBy('position')->pluck('text')->all());

        $record = $this->store(['dosage_instruction' => [[...$first, 'text' => 'only']], 'based_on' => []]);

        $this->assertSame(['only'], $record->dosageInstructions->pluck('text')->all());
        $this->assertNull($record->basedOnId);
        $this->assertFalse($record->references->contains(static fn($reference): bool => $reference->pivot->field === 'basedOn'));
    }

    public function test_period_is_updated_with_the_record(): void
    {
        $this->store();
        $period = $this->store(['started_at' => '2026-10-26', 'ended_at' => '2026-11-02'])->period;

        $this->assertSame(1, $period->newQuery()->where($period->only(['periodable_type', 'periodable_id']))->count());
        $this->assertSame(
            ['start' => '2026-10-26', 'end' => '2026-11-02'],
            Repository::period()->toResource($period, preservePrecision: true),
        );
    }

    public function test_stored_record_can_not_change_its_type(): void
    {
        $this->store();

        $this->expectException(InvalidArgumentException::class);
        $this->store(type: MedicationRequestRequest::TYPE_PRESCRIPTION);
    }

    public function test_record_can_not_be_reassigned_to_another_patient(): void
    {
        $this->store();
        $this->person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'FEMALE']);

        $this->expectException(InvalidArgumentException::class);
        $this->store(['person' => ['id' => $this->person->uuid]]);
    }

    public function test_signing_is_recorded_before_the_prescription_is_stored(): void
    {
        $request = $this->store();
        $prescriptionUuid = (string) Str::uuid();
        Repository::medicationRequest()->recordSigned($request, ['id' => $prescriptionUuid, 'status' => 'ACTIVE']);

        $this->assertSame('signed', $request->status);
        $this->assertTrue($request->signedPrescriptionPending);
        $this->assertSame($prescriptionUuid, $request->ehealthPayload['active_id']);

        $this->expectException(InvalidArgumentException::class);
        Repository::medicationRequest()->recordSigned($request, ['id' => (string) Str::uuid(), 'status' => 'ACTIVE']);
    }

    protected function store(array $attributes = [], string $type = MedicationRequestRequest::TYPE_REQUEST): MedicationRequestRequest
    {
        $details = new MedicationRequestDetails([...$this->resource, ...$attributes]);
        Repository::medicationRequest()->syncMany([objectMapper()->map($details, MedicationRequestData::class)], $this->person, $type);

        return MedicationRequestRequest::whereUuid($this->resource['id'])->sole();
    }
}
