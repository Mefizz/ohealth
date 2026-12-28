<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\PeriodRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceRequestComplianceTest extends TestCase
{
    use DatabaseTransactions;

    private Person $person;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $this->travelTo(CarbonImmutable::parse('2026-10-29 23:30:00', (string) config('app.timezone')));
        $this->person = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
    }

    private function encounter(string $performer, string $end): Encounter
    {
        $encounter = Encounter::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'status' => 'finished',
            'episode_id' => Identifier::create(['value' => (string) Str::uuid()])->id,
            'performer_id' => Identifier::create(['value' => $performer])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id, 'ehealth_inserted_at' => now(),
        ]);
        app(PeriodRepository::class)->sync($encounter, ['start' => $end, 'end' => $end]);

        return $encounter;
    }

    public function test_reasons_use_submitted_patient_records(): void
    {
        $concept = CodeableConcept::create(['text' => 'Перевірений стан']);
        $context = Identifier::create(['value' => (string) Str::uuid()]);
        $condition = \App\Models\MedicalEvents\Sql\Condition::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'primary_source' => true,
            'context_id' => $context->id, 'code_id' => $concept->id, 'clinical_status' => 'active',
            'verification_status' => 'confirmed', 'onset_date' => now(), 'ehealth_inserted_at' => now(),
        ]);
        $observation = \App\Models\MedicalEvents\Sql\Observation::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'primary_source' => true,
            'code_id' => $concept->id, 'status' => 'valid', 'issued' => now(), 'ehealth_inserted_at' => now(),
        ]);
        $report = \App\Models\MedicalEvents\Sql\DiagnosticReport::create([
            'uuid' => (string) Str::uuid(), 'person_id' => $this->person->id, 'primary_source' => true,
            'code_id' => $context->id, 'recorded_by_id' => $context->id, 'status' => 'final', 'issued' => now(),
        ]);
        $foreign = $condition->replicate();
        $foreign->uuid = (string) Str::uuid();
        $foreign->personId = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'FEMALE'])->id;
        $foreign->save();
        $unsent = $condition->replicate();
        $unsent->uuid = (string) Str::uuid();
        $unsent->ehealthInsertedAt = null;
        $unsent->save();
        $finishedEncounter = $this->encounter((string) Str::uuid(), now()->toIso8601String());
        $acceptedInPackage = $unsent->replicate();
        $acceptedInPackage->uuid = (string) Str::uuid();
        $acceptedInPackage->contextId = Identifier::create(['value' => $finishedEncounter->uuid])->id;
        $acceptedInPackage->save();
        $catalog = app(\App\Repositories\MedicalEvents\DeviceRequestRequestRepository::class)->reasonOptions($this->person);
        $this->assertEqualsCanonicalizing([$condition->uuid, $acceptedInPackage->uuid], array_keys($catalog['condition']));
        $this->assertStringContainsString('Перевірений стан', $catalog['condition'][$condition->uuid]);
        $this->assertSame([$observation->uuid], array_keys($catalog['observation']));
        $this->assertSame([$report->uuid], array_keys($catalog['diagnostic_report']));
        $observation->update(['status' => 'entered_in_error']);
        $this->assertSame([], app(\App\Repositories\MedicalEvents\DeviceRequestRequestRepository::class)->reasonOptions($this->person)['observation']);
    }
}
