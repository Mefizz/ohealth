<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Enums\Person\MedicationRequestStatus;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\TestCase;

class CarePlanMedicationDocumentSyncTest extends TestCase
{
    use BuildsMedicationRequestResponses;
    use DatabaseTransactions;

    private function request(): MedicationRequestRequest
    {
        $person = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $basis = Identifier::create(['value' => (string) Str::uuid()]);

        return MedicationRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $person->id,
            'based_on_id' => $basis->id, 'status' => 'new',
            'request_number' => 'synthetic-request-number', 'medication_qty' => 1.25,
        ]);
    }

    public function test_linked_documents_can_be_serialized_without_lazy_loading_identifiers(): void
    {
        $request = $this->request();
        $activityUuid = $request->basedOn->value;
        $basis = Identifier::create(['value' => $activityUuid]);
        $concept = $basis->type()->create(['text' => 'Activity']);
        $concept->coding()->create(['system' => 'eHealth/resources', 'code' => 'activity']);
        $second = $request->replicate();
        $second->fill(['uuid' => (string) Str::uuid(), 'based_on_id' => $basis->id])->save();
        $previous = \Illuminate\Database\Eloquent\Model::preventsLazyLoading();
        \Illuminate\Database\Eloquent\Model::preventLazyLoading();

        try {
            $rows = (new CarePlanActivity(['uuid' => $activityUuid, 'kind' => 'medication_request']))
                ->requests()->with('basedOn.type.coding')->get()->keyBy('uuid')->toArray();

            $this->assertCount(2, $rows);
            $this->assertSame($activityUuid, $rows[$request->uuid]['basedOn']['identifier']['value']);
            $this->assertSame('activity', $rows[$second->uuid]['basedOn']['identifier']['type']['coding'][0]['code']);
        } finally {
            \Illuminate\Database\Eloquent\Model::preventLazyLoading($previous);
        }
    }

    public function test_sync_keeps_separate_signed_request_and_active_prescription_identities(): void
    {
        $request = $this->request();
        $prescription = $this->remotePrescription($request);
        $this->sync($request, [$prescription]);
        $this->sync($request, [[...$prescription, 'id' => $request->uuid, 'status' => 'SIGNED']], MedicationRequestRequest::TYPE_REQUEST);

        $stored = MedicationRequestRequest::whereUuid($prescription['id'])->sole();
        $this->assertSame('signed', $request->fresh()->status);
        $this->assertSame($prescription['id'], $request->fresh()->prescriptionUuid());
        $this->assertSame(MedicationRequestRequest::TYPE_PRESCRIPTION, $stored->resourceType);
        $this->assertSame('active', $stored->status);
        $this->assertNotSame($request->basedOnId, $stored->basedOnId);
        $this->assertSame($request->basedOn->value, $stored->basedOn->value);
        $this->assertSame(1.25, Repository::medicationRequest()->issuedCarePlanQuantity($request->basedOn->value));

        $identifierCount = Identifier::count();
        $this->sync($request, [$prescription]);
        $this->assertSame($identifierCount, Identifier::count());
        $this->assertSame(2, MedicationRequestRequest::wherePersonId($request->personId)->count());
    }

    #[DataProvider('releasingStatuses')]
    public function test_closed_prescription_releases_the_quantity_and_keeps_the_request_signed(string $status, string $stored): void
    {
        $request = $this->request();
        $prescription = $this->remotePrescription($request);
        $this->sync($request, [$prescription]);
        $this->sync($request, [[...$prescription, 'status' => $status]]);

        $this->assertSame('signed', $request->fresh()->status);
        $this->assertSame($stored, MedicationRequestStatus::resolve(MedicationRequestRequest::whereUuid($prescription['id'])->value('status'))->value);
        $this->assertSame(0.0, Repository::medicationRequest()->issuedCarePlanQuantity($request->basedOn->value));
    }

    public static function releasingStatuses(): array
    {
        return ['expired' => ['EXPIRED', 'expired'], 'entered in error' => ['ENTERED_IN_ERROR', 'entered-in-error']];
    }

    public function test_ambiguous_request_number_cannot_link_another_prescription(): void
    {
        $request = $this->request();
        $other = $request->replicate();
        $other->uuid = (string) Str::uuid();
        $other->save();
        $this->sync($request, [$this->remotePrescription($request)]);

        $this->assertSame('new', $request->fresh()->status);
        $this->assertSame('new', $other->fresh()->status);
    }

    public function test_patient_mismatch_rolls_back_the_sync(): void
    {
        $request = $this->request();

        try {
            $this->sync($request, [
                $this->remotePrescription($request),
                [...$this->remotePrescription($request), 'person' => ['id' => (string) Str::uuid()]],
            ]);
            $this->fail('Patient mismatch must be rejected.');
        } catch (InvalidArgumentException) {
            $this->assertSame('new', $request->fresh()->status);
            $this->assertSame(1, MedicationRequestRequest::wherePersonId($request->personId)->count());
        }
    }

    /**
     * Prescription eHealth created from the request.
     *
     * @return array<string, mixed>
     */
    private function remotePrescription(MedicationRequestRequest $request): array
    {
        $prescription = $this->medicationRequestResource([
            'id' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'request_number' => $request->requestNumber,
            'person' => ['id' => $request->person->uuid],
            'legal_entity' => ['id' => (string) Str::uuid()],
            'based_on' => [['identifier' => [
                'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'activity']]],
                'value' => $request->basedOn->value,
            ]]],
        ]);
        $prescription['medication_info']['medication_qty'] = 1.25;

        return $prescription;
    }

    private function sync(MedicationRequestRequest $request, array $resources, string $type = MedicationRequestRequest::TYPE_PRESCRIPTION): void
    {
        Repository::medicationRequest()->syncMany(array_map(
            static fn(array $resource): MedicationRequestData => objectMapper()->map(new MedicationRequestDetails($resource), MedicationRequestData::class),
            $resources,
        ), $request->person, $type);
    }
}
