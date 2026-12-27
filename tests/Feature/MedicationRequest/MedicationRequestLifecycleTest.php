<?php

declare(strict_types=1);

namespace Tests\Feature\MedicationRequest;

use App\Contracts\SignatureProvider;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Mappers\MedicationRequestMapper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Concerns\CreatesFhirRequestIdentifiers;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class MedicationRequestLifecycleTest extends TestCase
{
    use DatabaseTransactions;
    use CreatesFhirCarePlans;
    use CreatesFhirRequestIdentifiers;
    use MocksBasicDictionaries;

    protected Person $person;
    protected Encounter $encounter;
    protected Employee $employee;
    protected \App\Models\User $user;
    protected CarePlanActivity $carePlanActivity;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $this->travelTo(CarbonImmutable::parse('2026-10-29 23:30:00', (string) config('app.timezone')));
        $this->mockBasicDictionaries();
        $signatureService = Mockery::mock(SignatureProvider::class);
        $signatureService->shouldReceive('getCertificateAuthorities')->andReturn([]);
        $this->instance(SignatureProvider::class, $signatureService);

        // 1. Create Patient
        $this->person = Person::create([
            'uuid' => (string) Str::uuid(),
            'birth_date' => '1985-05-15',
            'gender' => 'MALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);

        $this->person->names()->create([
            'first_name' => 'Олексій',
            'last_name' => 'Коваль',
            'language' => 'uk'
        ]);

        // 2. Create Encounter & helpers
        $identifierId = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => (string) Str::uuid()])->id;
        $codingId = \App\Models\MedicalEvents\Sql\Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id;
        $ccId = \App\Models\MedicalEvents\Sql\CodeableConcept::create()->id;

        $this->encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => 'finished',
            'episode_id' => $identifierId,
            'class_id' => $codingId,
            'type_id' => $ccId,
            'ehealth_inserted_at' => now(),
        ]);

        // 3. Create Legal Entity
        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $legalEntity = \App\Models\LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $legalEntity);

        // 4. Create Employee
        $party = \App\Models\Relations\Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Іван',
            'last_name' => 'Петренко',
            'tax_id' => '9876543210',
            'birth_date' => '1980-08-08',
            'gender' => 'MALE',
        ]);

        $this->user = \App\Models\User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'ivan' . Str::random(5) . '@example.com',
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => 'Д-р Іван Петренко',
            'employee_type' => 'DOCTOR',
            'status' => 'APPROVED',
            'legal_entity_id' => $legalEntity->id,
            'is_active' => true,
            'position' => 'Doctor',
            'start_date' => now()->format('Y-m-d'),
            'user_id' => $this->user->id,
            'party_id' => $party->id,
        ]);

        $this->user->employees()->attach($this->employee->id);

        // A prescription may only be issued off a today's finished encounter performed by
        // this doctor (TV 3.9.1.1.2), so the fixture has to satisfy that gate.
        $performer = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => $this->employee->uuid]);
        $this->encounter->update(['performer_id' => $performer->id]);
        $this->encounter->period()->create([
            'start' => now()->startOfDay()->utc(),
            'end' => now()->utc(),
        ]);

        if (config('permission.teams')) {
            setPermissionsTeamId($legalEntity->id);
        }

        $this->grantMedicalEventAbilities($this->user);

        // 5. Create Care Plan & Medication Care Plan Activity
        $carePlan = $this->createFhirCarePlan([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->employee->legal_entity_id,
            'period_start' => now()->format('Y-m-d'),
            'title' => 'Affordable Medicines Plan',
            'status' => 'active',
        ]);
        $this->grantCarePlanWriteApproval($carePlan, $this->employee);

        $this->carePlanActivity = $this->createFhirCarePlanActivity([
            'uuid' => (string) Str::uuid(),
            'care_plan_id' => $carePlan->id,
            'author_id' => $this->employee->id,
            'status' => 'scheduled',
            'kind' => 'medication_request',
            'product_reference' => 'INN-101',
            'quantity' => 60.0,
            'program' => 'program-1',
        ]);
    }

    public function test_can_persist_medication_request_request_locally(): void
    {
        $repo = Repository::medicationRequest();

        $uuid = (string) Str::uuid();
        $payload = [
            'uuid' => $uuid,
            'employee_id' => $this->employee->id,
            'status' => 'draft',
            'medication_id' => 'INN-101',
            'medication_qty' => 60.0,
            'medication_program_id' => 'program-affordable-medicines',
            'intent' => 'order',
            // Repository resolves Identifier FKs from UUIDs (not activity/encounter row ids).
            'based_on_uuid' => $this->carePlanActivity->uuid,
            'context_uuid' => $this->encounter->uuid,
            'dosage_instructions' => [
                [
                    'sequence' => 1,
                    'text' => '1 tablet 2 times daily',
                    'patient_instruction' => 'Take with water',
                    'route' => 'oral',
                    'as_needed_boolean' => false,
                    'dose_and_rate' => [
                        [
                            'dose_quantity_value' => 1.0,
                            'dose_quantity_unit' => 'tab'
                        ]
                    ]
                ]
            ]
        ];

        $id = $repo->store($payload, $this->person->id);
        $this->assertGreaterThan(0, $id);

        $expectedBasedOnId = $this->fhirIdentifierId((string) $this->carePlanActivity->uuid);

        $this->assertDatabaseHas('medication_request_requests', [
            'id' => $id,
            'uuid' => $uuid,
            'medication_id' => 'INN-101',
            'person_id' => $this->person->id,
            'based_on_id' => $expectedBasedOnId,
        ]);

        $this->assertDatabaseHas('dosage_instructions', [
            'medication_request_request_id' => $id,
            'sequence' => 1,
            'patient_instruction' => 'Take with water'
        ]);
        $dosage = \App\Models\MedicalEvents\Sql\Medications\DosageInstruction::whereMedicationRequestRequestId($id)->firstOrFail();
        $this->assertSame('26643006', data_get($dosage->route, 'coding.0.code'));
        $this->assertSame('eHealth/SNOMED/route_codes', data_get($dosage->route, 'coding.0.system'));
    }

    public function test_can_map_to_fhir_payload(): void
    {
        $mapper = new MedicationRequestMapper();

        $payload = [
            'uuid' => (string) Str::uuid(),
            'status' => 'draft',
            'intent' => 'order',
            'medication_id' => 'INN-101',
            'medication_qty' => 30.0,
            'medication_program_id' => 'program-affordable-medicines',
            'based_on_uuid' => $this->carePlanActivity->uuid,
            'note' => 'Take in the morning',
            'dosage_instructions' => [
                [
                    'sequence' => 1,
                    'text' => '1 tablet daily',
                    'route' => 'oral',
                    'as_needed_boolean' => false,
                    'dose_and_rate' => [
                        [
                            'dose_quantity_value' => 1.0
                        ]
                    ]
                ]
            ]
        ];

        $uuids = [
            'person_uuid' => $this->person->uuid,
            'encounter_uuid' => $this->encounter->uuid,
            'employee_uuid' => $this->employee->uuid,
            'legal_entity_uuid' => (string) Str::uuid()
        ];

        $fhir = $mapper->toFhir($payload, $uuids);

        $this->assertEquals($payload['uuid'], $fhir['id']);
        $this->assertEquals('draft', $fhir['status']);
        $this->assertEquals('INN-101', $fhir['medicationReference']['identifier']['value']);
        $this->assertEquals('program-affordable-medicines', $fhir['program']['identifier']['value']);
        $this->assertEquals($this->carePlanActivity->uuid, $fhir['basedOn'][0]['identifier']['value']);
        $this->assertEquals('Take in the morning', $fhir['note']);
        $this->assertEquals(1.0, $fhir['dosageInstruction'][0]['doseAndRate'][0]['doseQuantity']['value']);
    }

    public function test_create_request_payload_uses_snomed_route_and_object_dose_and_rate(): void
    {
        $mapper = new MedicationRequestMapper();

        $payload = $mapper->toCreateRequestPayload(
            [
                'medication_id' => 'INN-101',
                'medication_qty' => 10.0,
                'started_at' => '2026-06-24',
                'ended_at' => '2026-07-03',
                'based_on_uuid' => $this->carePlanActivity->uuid,
                'dosage_instructions' => [
                    [
                        'sequence' => 1,
                        'text' => '1 tablet daily',
                        'route' => 'oral',
                        'as_needed_boolean' => false,
                        'dose_and_rate' => [
                            [
                                'dose_quantity_value' => 1.0,
                                'dose_quantity_unit' => 'tab',
                                'type' => ['coding' => [['system' => 'eHealth/dose_and_rate', 'code' => 'ordered']]],
                                'rate_ratio' => ['numerator' => ['value' => 1, 'unit' => 'tab'], 'denominator' => ['value' => 1, 'unit' => 'd']],
                            ],
                        ],
                        'max_dose_per_administration' => ['value' => 1.0, 'unit' => 'tab'],
                        'max_dose_per_period' => ['numerator' => ['value' => 1.0, 'unit' => 'tab'], 'denominator' => ['value' => 1.0, 'unit' => 'd']],
                    ],
                ],
            ],
            [
                'person_uuid' => $this->person->uuid,
                'employee_uuid' => $this->employee->uuid,
                'division_uuid' => (string) Str::uuid(),
            ],
            $this->carePlanActivity->carePlan->uuid,
        );

        $dosage = $payload['medication_request_request']['dosage_instruction'][0];

        $this->assertSame('26643006', $dosage['route']['coding'][0]['code']);
        $this->assertIsArray($dosage['dose_and_rate']);
        $this->assertFalse(array_is_list($dosage['dose_and_rate']));
        $this->assertSame('ordered', $dosage['dose_and_rate']['type']['coding'][0]['code']);
        $this->assertSame(1.0, $dosage['dose_and_rate']['dose_quantity']['value']);
    }
}
