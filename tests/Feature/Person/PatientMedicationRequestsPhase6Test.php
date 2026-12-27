<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Classes\eHealth\Api\Patient\MedicationRequest as MedicationRequestApi;
use App\Classes\eHealth\Api\Patient\MedicationRequestRequest as MedicationRequestRequestApi;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Livewire\Person\Records\PatientMedicationRequests;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\MedicationRequestRepository;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Mockery;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\TestCase;

class PatientMedicationRequestsPhase6Test extends TestCase
{
    use BuildsMedicationRequestResponses;
    use DatabaseTransactions;

    public function test_search_failures_show_a_message_without_internal_details(): void
    {
        $failures = [
            new EHealthConnectionException('Internal connection details'),
            new EHealthResponseException(new EHealthResponse(new Response(503, [], json_encode([
                'error' => ['message' => 'Internal upstream details'],
            ])))),
        ];

        foreach ($failures as $exception) {
            $this->mock(MedicationRequestRequestApi::class)->shouldReceive('getBySearchParams')->once()->andThrow($exception);

            Livewire::test(PatientMedicationRequests::class, [
                'legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null,
            ])->call('searchInEHealth')
                ->assertSet('eHealthResults', [])
                ->assertSet('isSearchMode', false)
                ->assertSeeHtml('role="alert"')
                ->assertDontSee('Internal connection details');
        }
    }

    protected User $user;

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $party = \App\Models\Relations\Party::create([
            'uuid' => (string) Str::uuid(),
            'first_name' => 'Олена',
            'last_name' => 'Коваленко',
            'tax_id' => '1122334455',
            'birth_date' => '1985-02-02',
            'gender' => 'FEMALE',
        ]);

        $this->user = User::create([
            'uuid' => (string) Str::uuid(),
            'email' => 'mr_p6_'.Str::random(6).'@example.com',
            'password' => Hash::make('password'),
            'party_id' => $party->id,
        ]);

        $typeId = \Illuminate\Support\Facades\DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? \Illuminate\Support\Facades\DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);

        $this->legalEntity = LegalEntity::create([
            'uuid' => (string) Str::uuid(),
            'status' => 'ACTIVE',
            'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId,
            'is_active' => true,
        ]);
        $this->instance('legalEntity', $this->legalEntity);

        $this->employee = Employee::create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $this->user->id,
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
            'birth_date' => '2001-02-23',
            'gender' => 'MALE',
            'patient_signed' => true,
            'process_disclosure_data_consent' => true,
        ]);
        $this->person->names()->create([
            'first_name' => 'Пацієнт',
            'last_name' => 'Якийсь',
            'language' => 'uk',
        ]);

        $this->actingAs($this->user);
        $this->grantMedicalEventAbilities($this->user, ['medication_request_request:read']);
    }

    public function test_repository_filters_by_status_period_and_source(): void
    {
        $repo = app(MedicationRequestRepository::class);

        $repo->store([
            'uuid' => (string) Str::uuid(),
            'employee_id' => $this->employee->id,
            'status' => 'active',
            'medication_id' => (string) Str::uuid(),
            'medication_qty' => 2,
            'started_at' => '2026-01-10',
            'ended_at' => '2026-02-10',
            'intent' => 'order',
            'category' => 'community',
            'source' => MedicationRequestRequest::SOURCE_LOCAL,
        ], $this->person->id);

        $repo->store([
            'uuid' => (string) Str::uuid(),
            'employee_id' => $this->employee->id,
            'status' => 'draft',
            'medication_id' => (string) Str::uuid(),
            'medication_qty' => 1,
            'started_at' => '2026-03-01',
            'ended_at' => '2026-03-20',
            'intent' => 'order',
            'category' => 'community',
            'source' => MedicationRequestRequest::SOURCE_LOCAL,
        ], $this->person->id);

        $this->storeRecord(['status' => 'active', 'medication_qty' => 1]);

        $active = $repo->searchByPersonId($this->person->id, [
            'status' => 'active',
            'started_at_from' => '2026-01-01',
            'started_at_to' => '2026-01-31',
            'source' => MedicationRequestRequest::SOURCE_LOCAL,
        ]);

        $this->assertCount(1, $active);
        $this->assertSame('active', strtolower((string) $active[0]['status']));

        $localOnly = $repo->searchByPersonId($this->person->id, [
            'source' => MedicationRequestRequest::SOURCE_LOCAL,
        ]);
        $this->assertCount(2, $localOnly);

        $ehealth = $repo->searchEHealthPrescriptionsByPersonId($this->person->id);
        $this->assertCount(1, $ehealth);
    }

    public function test_registry_row_maps_payload_name_and_camel_case_fields(): void
    {
        $uuid = (string) Str::uuid();
        app(MedicationRequestRepository::class)->store([
            'uuid' => $uuid,
            'employee_id' => $this->employee->id,
            'status' => 'active',
            'request_number' => '0000-TEST-1234-ABCD',
            'medication_id' => (string) Str::uuid(),
            'medication_qty' => 7,
            'started_at' => '2026-08-12',
            'ended_at' => '2026-09-11',
            'intent' => 'order',
            'category' => 'community',
            'ehealth_payload' => [
                'category' => 'community',
                'medication_info' => [
                    'medication_name' => 'симвастатин 20 мг, Таблетка',
                ],
                'medical_program' => [
                    'name' => 'Рецептурні лікарські засоби',
                ],
            ],
        ], $this->person->id);

        $rows = app(MedicationRequestRepository::class)->searchByPersonId($this->person->id, [
            'source' => MedicationRequestRequest::SOURCE_LOCAL,
        ]);

        $this->assertCount(1, $rows);
        $this->assertSame('0000-TEST-1234-ABCD', $rows[0]['requestNumber']);
        $this->assertSame('симвастатин 20 мг, Таблетка', $rows[0]['medicationName']);
        $this->assertSame('7', $rows[0]['medicationQty']);
        $this->assertSame('12.08.2026 — 11.09.2026', $rows[0]['periodLabel']);
        $this->assertSame('Рецептурні лікарські засоби', $rows[0]['programName']);
        $this->assertSame('Амбулаторно', $rows[0]['categoryLabel']);
        $this->assertSame('—', $rows[0]['basisLabel']);
        $this->assertNull($rows[0]['encounterId']);
        $this->assertSame('Активний', $rows[0]['statusLabel']);

        $encounterUuid = (string) Str::uuid();
        $context = Identifier::create(['value' => $encounterUuid]);
        $category = CodeableConcept::create(['text' => 'community']);
        $standalone = new MedicationRequestRequest([
            'uuid' => (string) Str::uuid(),
            'status' => 'active',
            'category_id' => $category->id,
            'context_id' => $context->id,
            'medication_qty' => 7,
        ]);
        $standalone->setRelation('category', $category);
        $standalone->setRelation('context', $context);

        $mapped = app(MedicationRequestRepository::class)->toPatientRegistryRow(
            $standalone,
            [],
            [$encounterUuid => 23]
        );
        $this->assertSame('Взаємодія', $mapped['basisLabel']);
        $this->assertSame(23, $mapped['encounterId']);
        $this->assertNull($mapped['carePlanId']);

        $activityUuid = (string) Str::uuid();
        $basedOn = Identifier::create(['value' => $activityUuid]);
        $fromPlan = new MedicationRequestRequest([
            'uuid' => (string) Str::uuid(),
            'status' => 'active',
            'category_id' => $category->id,
            'based_on_id' => $basedOn->id,
            'context_id' => $context->id,
            'medication_qty' => 7,
        ]);
        $fromPlan->setRelation('category', $category);
        $fromPlan->setRelation('basedOn', $basedOn);
        $fromPlan->setRelation('context', $context);

        $activityRow = (new CarePlanActivity())->forceFill(['id' => 42, 'uuid' => $activityUuid, 'care_plan_id' => 7]);
        $planMapped = app(MedicationRequestRepository::class)->toPatientRegistryRow(
            $fromPlan,
            [$activityUuid => $activityRow],
            [$encounterUuid => 9]
        );
        $this->assertSame('План лікування', $planMapped['basisLabel']);
        $this->assertSame(42, $planMapped['activityId']);
        $this->assertSame(7, $planMapped['carePlanId']);
        $this->assertSame(9, $planMapped['encounterId']);
    }

    public function test_switch_tab_resets_search_mode(): void
    {
        Livewire::test(PatientMedicationRequests::class, [
            'legalEntity' => $this->legalEntity,
            'person' => $this->person,
            'preperson' => null,
        ])
            ->set('isSearchMode', true)
            ->call('switchTab', 'prescriptions')
            ->assertSet('activeTab', 'prescriptions')
            ->assertSet('isSearchMode', false);
    }

    public function test_imported_request_stays_in_requests_tab_and_keeps_its_author(): void
    {
        $record = $this->storeRecord(['status' => 'new', 'employee_id' => $this->employee->id], MedicationRequestRequest::TYPE_REQUEST);
        $this->mock(MedicationRequestRequestApi::class)->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, [])
            ->andReturn($this->medicationRequestList([$this->remoteRecord(['id' => $record->uuid, 'status' => 'NEW', 'request_number' => '0000-NEW'])]));

        Livewire::test(PatientMedicationRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null])
            ->call('searchInEHealth')
            ->call('saveFromEHealth', $record->uuid)
            ->assertSet('medicationRequests.0.uuid', $record->uuid)
            ->assertSet('prescriptions', [])
            ->assertSet('isSearchMode', false);

        $record->refresh();
        $this->assertSame($this->employee->id, $record->employeeId);
        $this->assertSame('0000-NEW', $record->requestNumber);
        $this->assertSame('Synthetic medication', data_get($record->ehealthPayload, 'medication_info.medication_name'));
    }

    public function test_external_request_is_not_classified_as_a_signed_prescription(): void
    {
        $this->storeRecord(['status' => 'new'], MedicationRequestRequest::TYPE_REQUEST);
        $repo = app(MedicationRequestRepository::class);

        $this->assertCount(1, $repo->searchByPersonId($this->person->id, ['resource_type' => MedicationRequestRequest::TYPE_REQUEST]));
        $this->assertSame([], $repo->searchEHealthPrescriptionsByPersonId($this->person->id));
    }

    public function test_import_cannot_reassign_a_record_to_another_patient(): void
    {
        $other = Person::create(['uuid' => (string) Str::uuid(), 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $record = $this->storeRecord(['status' => 'active', 'person_id' => $other->id]);
        $this->mock(MedicationRequestApi::class)->shouldReceive('getBySearchParams')->once()
            ->andReturn($this->medicationRequestList([$this->remoteRecord(['id' => $record->uuid, 'status' => 'REJECTED'])]));

        Livewire::test(PatientMedicationRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null])
            ->call('switchTab', 'prescriptions')
            ->call('searchInEHealth')
            ->call('saveFromEHealth', $record->uuid)
            ->assertSee(__('medication-requests.import_failed'));

        $this->assertSame($other->id, $record->fresh()->personId);
        $this->assertSame('active', $record->fresh()->status);
    }

    public function test_search_payload_cannot_be_replaced_by_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(PatientMedicationRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null])
            ->set('eHealthResults', [['id' => (string) Str::uuid(), 'status' => 'active']]);
    }

    public function test_active_tab_cannot_be_replaced_by_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(PatientMedicationRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null])
            ->set('activeTab', 'prescriptions');
    }

    public function test_reimport_reclassifies_historical_cache_without_duplicating_uuid(): void
    {
        $historical = $this->storeRecord(['status' => 'active']);
        $this->mock(MedicationRequestRequestApi::class)->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, [])
            ->andReturn($this->medicationRequestList([$this->remoteRecord(['id' => $historical->uuid, 'status' => 'NEW'])]));

        Livewire::test(PatientMedicationRequests::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null])
            ->assertSee(__('medication-requests.legacy_import_note'))
            ->call('searchInEHealth')
            ->call('saveFromEHealth', $historical->uuid)
            ->assertSet('medicationRequests.0.uuid', $historical->uuid)
            ->assertSet('prescriptions', []);

        $this->assertSame(1, MedicationRequestRequest::whereUuid($historical->uuid)->count());
        $this->assertSame(MedicationRequestRequest::TYPE_REQUEST, $historical->fresh()->resourceType);
    }

    /**
     * Record of the patient stored without its details.
     */
    private function storeRecord(array $attributes, string $type = MedicationRequestRequest::TYPE_PRESCRIPTION): MedicationRequestRequest
    {
        return MedicationRequestRequest::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id,
            'source' => MedicationRequestRequest::SOURCE_EHEALTH, 'resource_type' => $type, ...$attributes,
        ]);
    }

    /**
     * Record of the patient as eHealth returns it.
     *
     * @return array<string, mixed>
     */
    private function remoteRecord(array $attributes): array
    {
        return $this->medicationRequestResource([
            'person' => ['id' => $this->person->uuid], 'employee' => ['id' => $this->employee->uuid],
            'legal_entity' => ['id' => $this->legalEntity->uuid], ...$attributes,
        ]);
    }

    public function test_synchronization_is_offered_only_with_the_read_permission(): void
    {
        $parameters = ['legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null];
        Livewire::test(PatientMedicationRequests::class, $parameters)->assertSee(__('medication-requests.synchronize'));

        $this->user->revokePermissionTo('medication_request:read');
        Livewire::test(PatientMedicationRequests::class, $parameters)->assertDontSee(__('medication-requests.synchronize'));
    }

    public function test_local_filters_and_reset_work_on_both_tabs(): void
    {
        $repo = app(MedicationRequestRepository::class);
        $matching = [
            'request_number' => '0000-FILTER-1234',
            'status' => 'active',
            'started_at' => '2026-01-10',
            'ended_at' => '2026-02-10',
        ];
        $variants = [
            [],
            ['request_number' => '0000-OTHER-1234'],
            ['status' => 'draft'],
            ['started_at' => '2026-01-09'],
            ['started_at' => '2026-01-11'],
            ['ended_at' => '2026-02-09'],
            ['ended_at' => '2026-02-11'],
        ];

        foreach ([
            'requests' => MedicationRequestRequest::TYPE_REQUEST,
            'prescriptions' => MedicationRequestRequest::TYPE_PRESCRIPTION,
        ] as $tab => $resourceType) {
            $matchingUuid = (string) Str::uuid();
            foreach ($variants as $index => $override) {
                $this->storeRecord(array_replace($matching, $override, [
                    'uuid' => $index === 0 ? $matchingUuid : (string) Str::uuid(),
                ]), $resourceType);
            }

            $property = $tab === 'requests' ? 'medicationRequests' : 'prescriptions';
            Livewire::test(PatientMedicationRequests::class, [
                'legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null,
            ])
                ->call('switchTab', $tab)
                ->set('searchRequestNumber', 'FILTER')
                ->set('filterStatus', 'ACTIVE')
                ->set('filterStartedAtFrom', '2026-01-10')
                ->set('filterStartedAtTo', '2026-01-10')
                ->set('filterEndedAtFrom', '2026-02-10')
                ->set('filterEndedAtTo', '2026-02-10')
                ->set('isSearchMode', true)
                ->call('applyFilters')
                ->assertSet('isSearchMode', false)
                ->assertSet($property, fn ($rows) => count($rows) === 1 && $rows[0]['uuid'] === $matchingUuid)
                ->call('resetFilters')
                ->assertSet('searchRequestNumber', '')
                ->assertSet('filterStatus', '')
                ->assertSet('filterStartedAtFrom', '')
                ->assertSet('filterStartedAtTo', '')
                ->assertSet('filterEndedAtFrom', '')
                ->assertSet('filterEndedAtTo', '')
                ->assertSet($property, fn ($rows) => count($rows) === count($variants));
        }
    }

    public function test_search_button_uses_visible_filters_and_imports_on_both_tabs(): void
    {
        $this->grantMedicalEventAbilities($this->user, ['medication_request:read']);

        foreach (['requests' => MedicationRequestRequestApi::class, 'prescriptions' => MedicationRequestApi::class] as $tab => $api) {
            $uuid = (string) Str::uuid();
            $filters = $tab === 'requests' ? ['status' => 'ACTIVE'] : ['request_number' => '0000-API-1234', 'status' => 'active'];
            $this->mock($api)->shouldReceive('getBySearchParams')->once()->with($this->person->uuid, $filters)
                ->andReturn($this->medicationRequestList([
                    $this->remoteRecord(['id' => $uuid, 'status' => 'active', 'request_number' => '0000-API-1234']),
                ]));

            $property = $tab === 'requests' ? 'medicationRequests' : 'prescriptions';
            Livewire::test(PatientMedicationRequests::class, [
                'legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null,
            ])
                ->call('switchTab', $tab)
                ->assertSeeHtml('wire:click="searchInEHealth"')
                ->assertSee(__('medication-requests.search_in_ehealth'))
                ->assertDontSeeHtml('openGroupActions')
                ->set('searchRequestNumber', '0000-API-1234')
                ->set('filterStatus', 'active')
                ->call('searchInEHealth')
                ->assertSet('isSearchMode', true)
                ->assertSee('0000-API-1234')
                ->assertSeeHtml('wire:click="saveFromEHealth(\''.$uuid.'\')"')
                ->call('saveFromEHealth', $uuid)
                ->assertSet('isSearchMode', false)
                ->assertSet($property.'.0.uuid', $uuid)
                ->assertSee(__('medication-requests.import_saved'));
        }
    }

    public function test_basis_links_are_visible_without_expanding_on_both_tabs(): void
    {
        $rows = [
            ['uuid' => (string) Str::uuid(), 'status' => 'active', 'basisLabel' => 'План лікування', 'carePlanId' => 7],
            ['uuid' => (string) Str::uuid(), 'status' => 'active', 'basisLabel' => 'Взаємодія', 'encounterId' => 9],
        ];
        $repo = Mockery::mock(MedicationRequestRepository::class);
        $repo->shouldReceive('searchByPersonId')->andReturn($rows);
        $repo->shouldReceive('searchEHealthPrescriptionsByPersonId')->andReturn($rows);
        $this->instance(MedicationRequestRepository::class, $repo);

        $component = Livewire::test(PatientMedicationRequests::class, [
            'legalEntity' => $this->legalEntity, 'person' => $this->person, 'preperson' => null,
        ]);
        foreach (['requests', 'prescriptions'] as $tab) {
            $component->call('switchTab', $tab)
                ->assertSet('expandedUuid', null)
                ->assertSeeHtml('href="'.route('care-plans.show', [$this->legalEntity, 7]).'"')
                ->assertSeeHtml('href="'.route('persons.encounters.package.show', [$this->legalEntity, 'person' => $this->person->id, 'encounter' => 9]).'"');
        }
    }
}
