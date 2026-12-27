<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\DeviceDefinition as DeviceDefinitionApi;
use App\Dto\CarePlanActivity\Ehealth as CarePlanActivityEhealth;
use App\Enums\Contract\ContractStatus;
use App\Enums\DeviceRequest\CodeType;
use App\Enums\JobStatus;
use App\Livewire\CarePlan\Activity\CarePlanDeviceActivity;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Livewire\CarePlan\CarePlanShow;
use App\Models\CarePlan;
use App\Models\Contracts\Contract;
use App\Models\LegalEntity;
use App\Repositories\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\Concerns\CachesDeviceDictionaries;

class CarePlanDeviceActivityTest extends CarePlanActivityFormTestCase
{
    use BuildsDeviceRequestResponses;
    use CachesDeviceDictionaries;

    protected const string MODEL = '55555555-5555-4555-8555-555555555555';

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDeviceDictionaries();
        $this->answer();
    }

    public function test_type_is_planned_under_a_program_in_whole_packages_for_the_period(): void
    {
        $carePlan = $this->addCarePlan();
        $observation = $this->addObservation($carePlan);

        $component = $this->create($carePlan)
            ->assertSet('showDrawer', true)
            ->assertSet('form.programId', '')
            ->set('form.programId', self::PROGRAM)
            ->set('form.startedAt', '10.12.2026')
            ->set('form.endedAt', '24.12.2026')
            ->call('selectType', self::STRIPS)
            ->assertSet('device.name', 'Тест-смужки')
            ->assertSet('form.quantityCode', 'piece')
            ->assertSet('form.quantity', null);

        $this->assertSame([50, 100, 150], $component->instance()->quantityOptions());

        $component->set('form.quantity', '150')
            ->call('addReason', 'observation', $observation->uuid)
            ->set('form.goal', 'diabetes_care')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showDrawer', false)
            ->assertDispatched('care-plan-activity-updated');

        Http::assertSentCount(1);
        Http::assertSent(static fn(Request $request): bool => $request['medical_program_id'] === self::PROGRAM
            && $request['classification_type_code'] === '30221');

        $activity = $this->activityOf($carePlan);
        $detail = Repository::carePlanActivity()->getResource($activity)['detail'];
        $this->assertSame('draft', $activity->status);
        $this->assertSame('device_request', $detail['kind']);
        $this->assertSame(['system' => self::SYSTEM, 'code' => '30221'], [
            'system' => data_get($detail, 'productCodeableConcept.coding.0.system'),
            'code' => data_get($detail, 'productCodeableConcept.coding.0.code'),
        ]);
        $this->assertNull($detail['productReference'] ?? null);
        $this->assertSame(self::PROGRAM, data_get($detail, 'program.identifier.value'));
        $this->assertEquals(150, $detail['quantity']['value']);
        $this->assertSame('device_unit', $detail['quantity']['system']);
        $this->assertSame('piece', $detail['quantity']['code']);
        $this->assertSame($observation->uuid, data_get($detail, 'reasonReference.0.identifier.value'));
    }

    public function test_type_without_a_program_needs_neither_ehealth_nor_a_quantity(): void
    {
        $carePlan = $this->addCarePlan();

        $this->create($carePlan)
            ->call('selectType', self::STRIPS)
            ->call('save')
            ->assertHasNoErrors();

        Http::assertNothingSent();
        $activity = $this->activityOf($carePlan);
        $this->assertNull($activity->quantityQuantity);
        $this->assertNull($activity->programUuid());

        $this->open($carePlan)
            ->dispatch('edit-care-plan-device-activity', activityId: $activity->id)
            ->assertSet('form.codeType', CodeType::CLASSIFICATION_TYPE->value)
            ->assertSet('form.productId', '30221')
            ->assertSet('form.quantity', null)
            ->assertSet('form.quantityCode', 'piece')
            ->set('form.quantity', 3)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertEquals(3, $this->activityOf($carePlan)->quantityQuantity->value);
    }

    public function test_model_is_found_by_its_name_and_edited_with_the_limits_from_ehealth(): void
    {
        $carePlan = $this->addCarePlan();

        $this->requestModel($carePlan)
            ->assertSet('form.quantity', 50)
            ->call('save')
            ->assertHasNoErrors();

        $activity = $this->activityOf($carePlan);
        $detail = Repository::carePlanActivity()->getResource($activity)['detail'];
        $this->assertSame(self::MODEL, data_get($detail, 'productReference.identifier.value'));
        $this->assertSame('device_definition', data_get($detail, 'productReference.identifier.type.coding.0.code'));
        $this->assertNull($detail['productCodeableConcept'] ?? null);

        $this->open($carePlan)
            ->dispatch('edit-care-plan-device-activity', activityId: $activity->id)
            ->assertSet('showDrawer', true)
            ->assertSet('form.codeType', CodeType::DEVICE_DEFINITION->value)
            ->assertSet('device.name', 'Тест-смужки')
            ->set('form.quantity', 100)
            ->call('prepareSignature')
            ->assertHasNoErrors()
            ->assertDispatched('sign-care-plan-activity', activityId: $activity->id);

        $stored = $this->activityOf($carePlan);
        $this->assertSame($activity->uuid, $stored->uuid);
        $this->assertEquals(100, $stored->quantityQuantity->value);
        $payload = objectMapper()->map($stored, CarePlanActivityEhealth::class)->toArray();
        $this->assertSame(100, $payload['detail']['quantity']['value']);
        $this->assertSame(self::MODEL, $payload['detail']['product_reference']['identifier']['value']);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string  $field
     * @param  string  $programId
     */
    #[DataProvider('invalidDrafts')]
    public function test_invalid_draft_is_not_stored(array $values, string $field, string $programId = ''): void
    {
        $carePlan = $this->addCarePlan();

        $this->requestModel($carePlan, $programId)
            ->set('form.quantity', 50)
            ->set($values)
            ->call('save')
            ->assertHasErrors($field);

        $this->assertSame(0, $carePlan->activities()->count());
    }

    public static function invalidDrafts(): array
    {
        return [
            'no quantity of a model' => [['form.quantity' => ''], 'form.quantity'],
            'negative quantity' => [['form.quantity' => -50], 'form.quantity'],
            'fraction' => [['form.quantity' => 50.5], 'form.quantity'],
            'part of a package' => [['form.quantity' => 60], 'form.quantity'],
            'unit of no package' => [['form.quantityCode' => 'pair'], 'form.quantityCode'],
            'no quantity under a program' => [['form.quantity' => ''], 'form.quantity', self::PROGRAM],
            'more than the program allows for the period' => [['form.quantity' => 150], 'form.quantity', self::PROGRAM],
            'no period under a program' => [['form.startedAt' => '', 'form.endedAt' => ''], 'form.startedAt', self::PROGRAM],
            'another program without its device' => [['form.programId' => self::PLAN_PROGRAM], 'form.productId', self::PROGRAM],
            'another way without its device' => [['form.codeType' => 'CLASSIFICATION_TYPE'], 'form.productId'],
        ];
    }

    public function test_program_sets_the_way_a_device_is_requested(): void
    {
        $this->cachePrograms(['device_request_allowed_code_types' => ['DEVICE_DEFINITION']]);

        $this->create($this->addCarePlan())
            ->assertSet('form.codeType', CodeType::CLASSIFICATION_TYPE->value)
            ->set('form.programId', self::PROGRAM)
            ->assertSet('form.codeType', CodeType::DEVICE_DEFINITION->value)
            ->set('form.codeType', CodeType::CLASSIFICATION_TYPE->value)
            ->call('selectType', self::STRIPS)
            ->call('save')
            ->assertHasErrors('form.codeType');
    }

    public function test_program_has_to_cover_the_providing_conditions_of_the_care_plan(): void
    {
        $this->cachePrograms(['providing_conditions_allowed' => ['INPATIENT']]);
        $carePlan = $this->addCarePlan();

        $this->requestModel($carePlan, self::PROGRAM)
            ->set('form.quantity', 50)
            ->call('save')
            ->assertHasErrors('form.programId');
        $this->assertSame(0, $carePlan->activities()->count());
    }

    public function test_model_the_program_does_not_plan_is_not_offered(): void
    {
        $this->answer([$this->deviceDefinitionResource(['program_devices' => [[
            'id' => 'e477a845-972b-47a1-8ca3-1c71e4fd00c2', 'start_date' => '2026-01-01', 'end_date' => null,
            'device_request_allowed' => true, 'care_plan_activity_allowed' => false, 'max_daily_count' => 10,
        ]]])]);

        $this->create($this->addCarePlan())
            ->set('form.programId', self::PROGRAM)
            ->set('form.codeType', CodeType::DEVICE_DEFINITION->value)
            ->set('modelQuery', 'Тест')
            ->call('searchModels')
            ->assertSet('foundModels', [])
            ->assertSee(__('device-requests.no_devices'))
            ->set('form.codeType', CodeType::CLASSIFICATION_TYPE->value)
            ->call('selectType', self::STRIPS)
            ->set('form.quantity', 50)
            ->call('save')
            ->assertHasErrors('form.productId');
    }

    public function test_malformed_response_is_not_used(): void
    {
        $this->answer([['id' => self::MODEL, 'name' => 'Без типу']]);
        $carePlan = $this->addCarePlan();

        $this->create($carePlan)
            ->set('form.programId', self::PROGRAM)
            ->call('selectType', self::STRIPS)
            ->assertSet('device', null)
            ->assertSee(__('device-requests.devices_unavailable'))
            ->call('save')
            ->assertHasErrors('form.productId');
        $this->assertSame(0, $carePlan->activities()->count());
    }

    public function test_only_programs_of_the_synchronized_contracts_in_force_are_offered(): void
    {
        foreach ([[ContractStatus::VERIFIED, self::PROGRAM], [ContractStatus::TERMINATED, self::PLAN_PROGRAM]] as [$status, $programId]) {
            Contract::create([
                'uuid' => Str::uuid()->toString(),
                'legal_entity_id' => $this->legalEntity->id,
                'contractor_legal_entity_id' => $this->legalEntity->uuid,
                'contractor_owner_id' => Str::uuid()->toString(),
                'status' => $status->value,
                'contract_number' => 'TEST-' . $status->value,
                'medical_programs' => [$programId],
            ]);
        }

        $hint = __('care-plan.device_program_participation_sync_hint');
        $component = $this->create($this->addCarePlan())->assertSee($hint);
        $this->assertSame([self::PROGRAM, self::PLAN_PROGRAM], array_keys($component->instance()->programs()));

        $this->legalEntity->setEntityStatus(JobStatus::COMPLETED, LegalEntity::ENTITY_CONTRACT);
        $component = $this->create($this->addCarePlan())->assertDontSee($hint);
        $this->assertSame([self::PROGRAM], array_keys($component->instance()->programs()));
        Http::assertNothingSent();
    }

    public function test_pages_of_the_care_plan_offer_the_drawer(): void
    {
        $carePlan = $this->addCarePlan();
        $this->create($carePlan)->call('selectType', self::STRIPS)->call('save')->assertHasNoErrors();
        $activity = $this->activityOf($carePlan);
        $edit = '$dispatch(\'edit-care-plan-device-activity\', { activityId: ' . $activity->id . ' })';

        Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan])
            ->assertSeeLivewire(CarePlanDeviceActivity::class)
            ->assertSeeHtml('$dispatch(\'create-care-plan-device-activity\')')
            ->assertSeeHtml($edit);
        Livewire::test(CarePlanActivityShow::class, ['carePlan' => $carePlan, 'activity' => $activity])
            ->assertSeeLivewire(CarePlanDeviceActivity::class)
            ->assertSeeHtml($edit);
    }

    protected function open(CarePlan $carePlan): Testable
    {
        return Livewire::test(CarePlanDeviceActivity::class, ['carePlanId' => $carePlan->id]);
    }

    protected function create(CarePlan $carePlan): Testable
    {
        return $this->open($carePlan)->dispatch('create-care-plan-device-activity');
    }

    protected function requestModel(CarePlan $carePlan, string $programId = ''): Testable
    {
        return $this->create($carePlan)
            ->set('form.programId', $programId)
            ->set('form.codeType', CodeType::DEVICE_DEFINITION->value)
            ->set('modelQuery', 'Тест')
            ->call('searchModels')
            ->call('selectModel', self::MODEL);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function cachePrograms(array $settings): void
    {
        $this->cacheDictionary(MedicalProgramDictionary::KEY, [
            ['id' => self::PROGRAM, 'name' => 'Тест-смужки', 'type' => 'DEVICE', 'is_active' => true, 'medical_program_settings' => $settings],
        ]);
    }

    /**
     * Answer the requests for models of devices.
     *
     * @param  list<array<string, mixed>>|null  $models
     */
    protected function answer(?array $models = null): void
    {
        $models ??= [$this->deviceDefinitionResource()];
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        $this->fakeEHealth([
            '*/device_definitions/*' => Http::response($this->eHealthBody($models[0])),
            '*/device_definitions*' => Http::response($this->eHealthBody($models)),
        ]);

        $factory = Http::getFacadeRoot();
        $api = new DeviceDefinitionApi($factory);
        $api->stub((fn() => $this->stubCallbacks)->call($factory));
        $this->instance(DeviceDefinitionApi::class, $api);
    }
}
