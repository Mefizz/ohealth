<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Classes\eHealth\Api\CarePlan;
use App\Models\Employee\Employee;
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
use Mockery;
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

    public function test_plan_details_render_local_references_and_status_reason_without_a_remote_read(): void
    {
        $resource = [
            'requisition' => 'PLAN-1234', 'status' => 'cancelled',
            'category' => ['coding' => [['system' => 'eHealth/care_plan_categories', 'code' => 'devices']]],
            'title' => '<script>unsafe</script>', 'period' => ['start' => '2026-10-10'],
            'encounter' => ['identifier' => ['value' => (string) Str::uuid()]],
            'supportingInfo' => [['identifier' => ['value' => (string) Str::uuid()]]],
            'addresses' => [],
            'statusReason' => ['coding' => [['code' => 'other', 'system' => 'eHealth/care_plan_cancel_reasons']], 'text' => 'Confirmed reason'],
            'note' => 'Note',
        ];
        $plan = new \App\Models\CarePlan(['uuid' => (string) Str::uuid(), 'status' => 'cancelled', 'person_id' => $this->person->id]);
        $repository = Mockery::mock(\App\Repositories\CarePlanRepository::class)->makePartial();
        $repository->shouldReceive('getResource')->once()->with($plan)->andReturn($resource);
        $this->instance(\App\Repositories\CarePlanRepository::class, $repository);
        $user = Mockery::mock(\App\Models\User::class);
        $user->shouldReceive('can')->once()->with('view', $plan)->andReturnTrue();
        \Illuminate\Support\Facades\Auth::shouldReceive('user')->once()->andReturn($user);
        $this->mock(CarePlan::class)->shouldNotReceive('getDetails');

        $component = new \App\Livewire\CarePlan\CarePlanShow();
        $component->carePlan = $plan;
        $component->refreshDisplayedDetails();
        $record = $component->remotePlanDetails;
        $this->assertSame('PLAN-1234', $record['requisition']);
        $this->assertSame('Confirmed reason', $record['status_reason']);
        $this->assertSame([__('care-plan.reference_unavailable')], $record['supporting_info']);
        $html = view('livewire.care-plan.remote-details', compact('record'))->render();
        foreach (['PLAN-1234', 'Confirmed reason', __('care-plan.no_end_date'), '&lt;script&gt;'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_plan_details_are_cleared_without_read_permission(): void
    {
        $plan = new \App\Models\CarePlan(['uuid' => (string) Str::uuid(), 'status' => 'active']);
        $user = Mockery::mock(\App\Models\User::class);
        $user->shouldReceive('can')->once()->with('view', $plan)->andReturnFalse();
        \Illuminate\Support\Facades\Auth::shouldReceive('user')->once()->andReturn($user);
        $service = Mockery::mock(\App\Classes\eHealth\Api\CarePlan::class);
        $service->shouldNotReceive('getDetails');
        $this->instance(\App\Classes\eHealth\Api\CarePlan::class, $service);
        $component = new \App\Livewire\CarePlan\CarePlanShow();
        $component->carePlan = $plan;
        $component->remotePlanDetails = ['requisition' => 'stale'];

        $component->refreshDisplayedDetails();

        $this->assertSame([], $component->remotePlanDetails);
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
