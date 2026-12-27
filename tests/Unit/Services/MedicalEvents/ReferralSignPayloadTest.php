<?php

declare(strict_types=1);

namespace Tests\Unit\Services\MedicalEvents;

use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Fhir;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Concerns\StoresServiceRequests;
use Tests\TestCase;

class ReferralSignPayloadTest extends TestCase
{
    use DatabaseTransactions;
    use StoresServiceRequests;

    protected Person $person;

    protected Encounter $encounter;

    protected Employee $employee;

    protected LegalEntity $legalEntity;

    protected function setUp(): void
    {
        parent::setUp();

        Model::preventAccessingMissingAttributes();

        $party = \App\Models\Relations\Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Іван',
            'last_name' => 'Петренко',
            'tax_id' => '9876543210',
            'birth_date' => '1980-08-08',
            'gender' => 'MALE',
        ]);

        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
                ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']),
            'is_active' => true,
        ]);

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'sr_sign_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $user->id,
            'legal_entity_id' => $this->legalEntity->id,
            'party_id' => $party->id,
            'employee_type' => 'DOCTOR',
            'status' => 'APPROVED',
            'position' => 'Doctor',
            'is_active' => true,
            'start_date' => now()->toDateString(),
        ]);

        $this->person = Person::create([
            'uuid' => (string) Str::uuid(),
            'birth_date' => '1990-05-05',
            'gender' => 'MALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        $identifierId = Identifier::create(['value' => (string) Str::uuid()])->id;
        $codingId = Coding::create([
            'code' => 'AMB',
            'system' => 'eHealth/encounter_classes',
        ])->id;
        $ccId = CodeableConcept::create()->id;

        $this->encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => 'finished',
            'episode_id' => $identifierId,
            'class_id' => $codingId,
            'type_id' => $ccId,
            'ehealth_inserted_at' => now(),
        ]);
    }

    public function test_group_of_services_keeps_its_identity_in_storage_and_signed_content(): void
    {
        $groupId = (string) Str::uuid();
        $record = $this->createDraft(['service_id' => $groupId, 'service_type' => 'service_group', 'quantity' => 2]);
        $resource = Repository::serviceRequest()->getResource($record);
        $content = Fhir::serviceRequest()->createContent($resource);

        $this->assertSame($groupId, data_get($resource, 'code.identifier.value'));
        $this->assertSame('service_group', data_get($resource, 'code.identifier.type.coding.0.code'));
        $this->assertSame($groupId, data_get($content, 'code.identifier.value'));
        $this->assertSame('service_group', data_get($content, 'code.identifier.type.coding.0.code'));
    }

    public function test_draft_keeps_subsecond_occurrence(): void
    {
        $period = ['start' => '2026-11-01T10:20:30.123456Z', 'end' => '2026-11-02T10:20:30.654321Z'];
        $record = $this->createDraft(['started_at' => $period['start'], 'ended_at' => $period['end'], 'quantity' => 1.25]);

        $this->assertSame($period, Repository::serviceRequest()->getResource($record)['occurrencePeriod']);
    }

    public function test_legacy_draft_is_not_read_without_its_conversion(): void
    {
        $record = $this->createDraft();
        $record->forceFill(['detailsSyncedAt' => null])->save();
        $this->expectException(InvalidArgumentException::class);
        Repository::serviceRequest()->getResource($record);
    }

    public function test_recoverable_draft_conversion_is_explicit_and_repeatable(): void
    {
        $record = $this->createDraft();
        $record->forceFill(['detailsSyncedAt' => null, 'quantity' => null])->save();
        $repo = Repository::serviceRequest();
        $preflight = $repo->backfillResources($this->person->id);
        $this->assertSame([], $preflight['errors']);
        $this->assertSame(0, $preflight['converted']);
        $this->assertNull($record->fresh()->detailsSyncedAt);
        $this->assertSame(1, $repo->backfillResources($this->person->id, true)['converted']);
        $resource = $repo->getResource($record->id);
        $this->assertSame($record->uuid, $resource['id']);
        $this->assertSame($this->employee->uuid, data_get($resource, 'requesterEmployee.identifier.value'));
        $this->assertSame(0, $repo->backfillResources($this->person->id, true)['converted']);
        $this->assertSame($resource, $repo->getResource($record->id));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createDraft(array $overrides = []): ServiceRequestRequest
    {
        $data = array_merge([
            'uuid' => (string) Str::uuid(),
            'employee_id' => $this->employee->id,
            'status' => 'draft',
            'started_at' => '2026-08-12',
            'ended_at' => '2026-11-12',
            'service_id' => (string) Str::uuid(),
            'quantity' => 1,
            'intent' => 'order',
            'category' => 'diagnostic_procedure',
            'context_uuid' => $this->encounter->uuid,
            'priority' => 'routine',
            'note' => 'standalone',
            'patient_instruction' => 'take documents',
            'inform_with' => (string) Str::uuid(),
        ], $overrides);

        $this->storeServiceRequest($data, $this->person->id, [
            'person_uuid' => $this->person->uuid,
            'encounter_uuid' => $this->encounter->uuid,
            'employee_uuid' => $this->employee->uuid,
            'legal_entity_uuid' => $this->legalEntity->uuid,
        ]);

        return ServiceRequestRequest::query()
            ->with(['basedOn', 'context', 'intent', 'category', 'priority'])
            ->where('uuid', $data['uuid'])
            ->firstOrFail();
    }

    public function test_uuid_author_context_is_saved_in_an_ordinary_referral_and_survives_a_partial_receipt(): void
    {
        $this->instance('legalEntity', $this->legalEntity);
        $repository = Repository::serviceRequest();
        $record = $this->createDraft();
        $uuid = $record->uuid;
        $this->assertSame($this->employee->id, $record->employeeId);
        $this->assertSame($this->employee->uuid, $record->requesterEmployee->value);
        $this->assertSame($this->legalEntity->uuid, $record->requesterLegalEntity->value);
        $resource = $repository->getResource($record);
        $this->assertSame('employee', data_get($resource, 'requesterEmployee.identifier.type.coding.0.code'));
        $signing = Fhir::serviceRequest()->createContent($resource);
        $this->assertSame($this->employee->uuid, data_get($signing, 'requester_employee.identifier.value'));
        $link = $repository->beginSubmission($record, ['status' => 'active']);
        RemoteEHealthLinksProcessing::finishServiceRequestSubmission($link, ['status' => 'processed', 'result' => ['id' => $uuid, 'status' => 'active', 'request_number' => 'synthetic-referral']]);
        $this->assertSame($this->employee->id, $record->fresh()->employeeId);
        $this->assertSame($resource['requesterEmployee'], $repository->getResource($record->fresh())['requesterEmployee']);
    }
}
