<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Enums\Status;
use App\Livewire\DeviceRequestRequest\PatientDeviceRequestRequestCreate;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Episode;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Models\Relations\Party;
use App\Models\User;
use App\Policies\DeviceRequestRequestPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CachesDeviceDictionaries;
use Tests\TestCase;

class DeviceRequestEncounterSelectionTest extends TestCase
{
    use CachesDeviceDictionaries;
    use DatabaseTransactions;

    private User $user;
    private LegalEntity $legalEntity;
    private Person $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 00:30:00', 'Europe/Kyiv'));
        config(['app.timezone' => 'Europe/Kyiv']);
        $this->legalEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'status' => 'ACTIVE']);
        $this->person = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $this->user = User::create(['uuid' => (string) Str::uuid(), 'email' => Str::uuid().'@example.com', 'password' => Hash::make('password'), 'party_id' => $this->party()->id]);
        $this->instance('legalEntity', $this->legalEntity);
        setPermissionsTeamId($this->legalEntity->id);
        $this->actingAs($this->user);
    }

    public function test_today_list_includes_another_active_position_of_the_same_party_without_a_pivot(): void
    {
        $this->cacheDeviceDictionaries();
        $first = $this->employee();
        $this->user->employees()->attach($first);
        $performer = $this->employee();
        $encounter = $this->encounter($performer);
        $this->encounter($performer, now()->subDay()->utc()->toIso8601String());
        $this->encounter($performer, status: 'draft');
        $this->encounter($performer, person: Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']));
        $this->encounter($this->employee(['party_id' => $this->party()->id]));
        $this->encounter($this->employee(['legal_entity_id' => LegalEntity::create(['uuid' => (string) Str::uuid()])->id]));
        $this->encounter($this->employee(['status' => Status::STOPPED->value]));
        $this->encounter($this->employee(['is_active' => false]));
        $this->encounter($this->employee(['employee_type' => 'RECEPTIONIST']));

        Livewire::test(PatientDeviceRequestRequestCreate::class, ['legalEntity' => $this->legalEntity, 'person' => $this->person])
            ->assertSet('encounters', static fn (array $choices): bool => array_column($choices, 'id') === [$encounter->id]);
        $selected = app(DeviceRequestRequestPolicy::class)->employee($this->user, 'device_request:write', $performer->uuid);
        $this->assertSame($performer->id, $selected->id);
    }

    public function test_policy_refuses_foreign_party_or_stopped_employee_even_with_a_pivot(): void
    {
        foreach ([['party_id' => $this->party()->id], ['status' => Status::STOPPED->value], ['is_active' => false]] as $attributes) {
            $employee = $this->employee($attributes);
            $this->user->employees()->attach($employee);
            $this->assertNull(app(DeviceRequestRequestPolicy::class)->employee($this->user, 'device_request:write', $employee->uuid));
        }
    }

    public function test_drafts_from_each_own_active_position_remain_available(): void
    {
        $ownDrafts = [];
        foreach ([$this->employee(), $this->employee(), $this->employee(['party_id' => $this->party()->id])] as $index => $employee) {
            $draft = DeviceRequestRequest::create([
                'uuid' => (string) Str::uuid(), 'employee_id' => $employee->id, 'person_id' => $this->person->id,
                'status' => 'draft', 'device_id' => 'test', 'request_payload' => ['data' => []],
            ]);
            if ($index < 2) {
                $ownDrafts[] = $draft->id;
            }
        }

        $drafts = DeviceRequestRequest::forPerson($this->person->id)->draftedBy($this->user, $this->legalEntity)->get();

        $this->assertEqualsCanonicalizing($ownDrafts, $drafts->pluck('id')->all());
    }

    private function party(): Party
    {
        return Party::create(['uuid' => (string) Str::uuid(), 'first_name' => 'Test', 'last_name' => 'Doctor']);
    }

    private function employee(array $attributes = []): Employee
    {
        return Employee::create(array_replace([
            'uuid' => (string) Str::uuid(), 'employee_type' => 'SPECIALIST', 'status' => Status::APPROVED->value,
            'legal_entity_id' => $this->legalEntity->id, 'party_id' => $this->user->partyId,
            'is_active' => true, 'position' => 'P1', 'start_date' => today()->toDateString(),
        ], $attributes));
    }

    private function episode(Person $person): Episode
    {
        return Episode::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $person->id, 'status' => 'active', 'name' => 'Епізод',
            'managing_organization_id' => Identifier::create(['value' => $this->legalEntity->uuid])->id,
        ]);
    }

    private function encounter(Employee $employee, ?string $end = null, string $status = 'finished', ?Person $person = null): Encounter
    {
        $encounter = Encounter::create([
            'uuid' => (string) Str::uuid(), 'person_id' => ($person ?? $this->person)->id, 'status' => $status,
            'episode_id' => Identifier::create(['value' => $this->episode($person ?? $this->person)->uuid])->id,
            'performer_id' => Identifier::create(['value' => $employee->uuid])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
        ]);
        $end ??= now()->utc()->toIso8601String();
        $encounter->period()->create(['start' => $end, 'end' => $end]);

        return $encounter;
    }
}
