<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Classes\eHealth\Api\CarePlan;
use App\Classes\eHealth\Api\Patient\DeviceRequest as DeviceRequestApi;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\PeriodRepository;
use App\Services\MedicalEvents\DeviceRequestLifecycleService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeviceRequestComplianceTest extends TestCase
{
    use DatabaseTransactions;

    private Person $person;
    private LegalEntity $legalEntity;
    private string $requestId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET LOCAL TIME ZONE 'UTC'");
        $this->travelTo(CarbonImmutable::parse('2026-10-29 23:30:00', (string) config('app.timezone')));
        $this->person = Person::create(['uuid' => (string) Str::uuid(), 'gender' => 'MALE']);
        $this->legalEntity = new LegalEntity(['uuid' => (string) Str::uuid()]);
        $this->requestId = (string) Str::uuid();
    }

    private function response(CarePlanDetails|CarePlanActivityDetails|array $data, array $urgent = [], array $paging = [], bool $validated = false): EHealthResponse
    {
        if ($validated) {
            $response = Mockery::mock(EHealthResponse::class);
            $response->shouldReceive('validate')->once()->andReturn($data);

            return $response;
        }

        return new EHealthResponse(new Response(200, [], json_encode(compact('data', 'urgent', 'paging'), JSON_THROW_ON_ERROR)));
    }

    private function service(): DeviceRequestLifecycleService
    {
        $service = Mockery::mock(DeviceRequestLifecycleService::class)->makePartial();
        $service->shouldReceive('authorizeAction')->andReturn(new Employee());

        return $service;
    }

    public function test_all_configuration_pages_are_read(): void
    {
        $pages = [];
        $items = app(DeviceRequestLifecycleService::class)->collectPages(function (int $page) use (&$pages): EHealthResponse {
            $pages[] = $page;

            return $this->response([['id' => $page]], paging: ['page_number' => $page, 'total_pages' => 3]);
        });
        $this->assertSame([1, 2, 3], $pages);
        $this->assertCount(3, $items);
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

    public function test_incomplete_paging_cannot_silently_change_rules(): void
    {
        $this->expectException(ValidationException::class);
        app(DeviceRequestLifecycleService::class)->collectPages(fn () => $this->response([['id' => 1]]));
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

    public static function actions(): array
    {
        return [['revoke', 'revoked', 'device_request_revoke_reasons'], ['mark_in_error', 'entered_in_error', 'device_request_mark_in_error_reasons']];
    }

    #[DataProvider('actions')]
    public function test_status_change_signs_full_remote_resource(string $action, string $status, string $dictionary): void
    {
        $remote = ['id' => $this->requestId, 'status' => 'active', 'requester_legal_entity' => ['identifier' => ['value' => $this->legalEntity->uuid]], 'reason' => [['display_value' => 'Причина']], 'parameter' => [['value_boolean' => false]], 'requisition' => 'ABCD-1234-5678-9012'];
        $service = $this->service();
        $service->shouldReceive('details')->andReturn($remote);
        $service->shouldReceive('dictionary')->with($dictionary)->andReturn(['wrong' => 'Помилка']);
        $signed = $service->actionContent($this->person, $this->legalEntity, $this->requestId, $action, 'wrong', 'Пояснення');
        $this->assertSame($status, $signed['status']);
        $this->assertSame($remote['parameter'], $signed['parameter']);
        $this->assertSame($remote['reason'], $signed['reason']);
        $this->assertSame($remote['requisition'], $signed['requisition']);
        $this->assertSame('Пояснення', $signed['status_reason']['text']);
    }

    public function test_mark_in_error_requires_explanation(): void
    {
        $service = $this->service();
        $service->shouldReceive('details')->andReturn(['status' => 'completed', 'requester_legal_entity' => ['identifier' => ['value' => $this->legalEntity->uuid]]]);
        $service->shouldReceive('dictionary')->andReturn(['wrong' => 'Помилка']);
        $this->expectException(ValidationException::class);
        $service->actionContent($this->person, $this->legalEntity, $this->requestId, 'mark_in_error', 'wrong', '');
    }

    private function smsApi(string $phone): DeviceRequestApi
    {
        $api = Mockery::mock(DeviceRequestApi::class);
        $api->shouldReceive('getById')->andReturn($this->response(['status' => 'active'], ['authentication_method_current' => ['type' => 'OTP', 'phone_number' => $phone]]));
        $this->instance(DeviceRequestApi::class, $api);

        return $api;
    }

    public function test_sms_is_once_even_without_local_request(): void
    {
        $api = $this->smsApi('+380***1234');
        $api->shouldReceive('resendSms')->once()->andReturn($this->response([]));
        $service = $this->service();
        $service->resendOnce($this->person, $this->legalEntity, $this->requestId, true, '+380***1234');
        $this->assertDatabaseHas('device_request_sms_resends', ['device_request_uuid' => $this->requestId]);
        $this->expectException(ValidationException::class);
        $service->resendOnce($this->person, $this->legalEntity, $this->requestId, true, '+380***1234');
    }

    public function test_phone_change_blocks_sms_before_claim(): void
    {
        $this->smsApi('+380***9876')->shouldNotReceive('resendSms');
        try {
            $this->service()->resendOnce($this->person, $this->legalEntity, $this->requestId, true, '+380***1234');
            $this->fail('Changed phone must be confirmed again.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('device_request_sms_resends', ['device_request_uuid' => $this->requestId]);
        }
    }

    public function test_sms_timeout_keeps_claim_to_prevent_duplicate(): void
    {
        $this->smsApi('+380***1234')->shouldReceive('resendSms')->once()->andThrow(new \RuntimeException('Timeout'));
        try {
            $this->service()->resendOnce($this->person, $this->legalEntity, $this->requestId, true, '+380***1234');
            $this->fail('Timeout must propagate.');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('device_request_sms_resends', ['device_request_uuid' => $this->requestId, 'confirmed_at' => null]);
        }
    }

    public function test_a5_printout_includes_identity_funding_code_and_parameters(): void
    {
        $programId = (string) Str::uuid();
        $api = Mockery::mock(DeviceRequestApi::class);
        $api->shouldReceive('getById')->andReturn($this->response(['requisition' => 'ABCD-1234-5678-9012', 'identity' => ['first_name' => 'Тест', 'last_name' => 'Пацієнт'], 'program' => ['identifier' => ['value' => $programId]], 'parameter' => [['value_boolean' => false]], 'dispense_valid_to' => '2026-11-10', 'requester' => ['display_value' => 'Лікар'], 'requester_legal_entity' => ['display_value' => 'Заклад']], ['authentication_method_current' => ['type' => 'OFFLINE'], 'verification_code' => '4321']));
        $this->instance(DeviceRequestApi::class, $api);
        $service = $this->service();
        $service->shouldReceive('program')->with($programId, false)->andReturn(['funding_source' => 'NHS']);
        $html = $service->printoutHtml($this->person, $this->requestId);
        foreach (['size: A5', 'CODE128A', 'ABCD-1234-5678-9012', '4321', 'NHS', 'Пацієнт', 'Заклад', 'Лікар', '2026-11-10', 'Ні'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function testPrintoutPreservesTheTypeCodeAndSystemAlongsideItsDisplay(): void
    {
        $api = Mockery::mock(DeviceRequestApi::class);
        $api->shouldReceive('getById')->once()->andReturn($this->response([
            'requisition' => 'ABCD-1234-5678-9012',
            'code' => ['coding' => [['code' => 'RAW-30221', 'system' => 'device_definition_classification_type', 'display' => 'Тест-смужки']]],
        ]));
        $this->instance(DeviceRequestApi::class, $api);
        $html = $this->service()->printoutHtml($this->person, $this->requestId);
        foreach (['RAW-30221', 'device_definition_classification_type', 'Тест-смужки'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_program_printout_without_auth_method_requires_code(): void
    {
        $api = Mockery::mock(DeviceRequestApi::class);
        $api->shouldReceive('getById')->andReturn($this->response(['requisition' => 'ABCD-1234-5678-9012', 'program' => ['identifier' => ['value' => (string) Str::uuid()]]]));
        $this->instance(DeviceRequestApi::class, $api);
        $service = $this->service();
        $service->shouldReceive('program')->andReturn([]);
        $this->expectException(ValidationException::class);
        $service->printoutHtml($this->person, $this->requestId);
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
