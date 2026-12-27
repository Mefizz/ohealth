<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Drug as DrugApi;
use App\Livewire\CarePlan\Activity\CarePlanMedicationActivity;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Livewire\CarePlan\CarePlanShow;
use App\Models\CarePlan;
use App\Repositories\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\MedicationProgramPicker;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class CarePlanMedicationActivityTest extends CarePlanActivityFormTestCase
{
    protected const string MEDICATION = '02b5e4de-22ec-429d-81f2-8faf44bd8c92';

    protected const string PROGRAM = '3e56c84a-808c-46a9-94d1-df4a439a50d2';

    protected function setUp(): void
    {
        parent::setUp();

        $this->cachePrograms();
        $this->answer();
    }

    public function test_new_activity_is_stored_as_a_draft_with_every_field(): void
    {
        $carePlan = $this->addCarePlan();
        $observation = $this->addObservation($carePlan);

        $this->create($carePlan)
            ->assertSet('showDrawer', true)
            ->assertSet('form.programId', MedicationProgramPicker::DEFAULT_ID)
            ->set('form.programId', self::PROGRAM)
            ->set('medicationQuery', 'Амоксицилін')
            ->call('searchMedications')
            ->assertSee('Амоксицилін 500 мг')
            ->call('selectMedication', self::MEDICATION)
            ->assertSet('foundMedications', [])
            ->assertSet('form.quantity', 20.0)
            ->assertSet('form.quantityCode', 'PILL')
            ->assertSet('form.dailyAmount', null)
            ->set('form.quantity', '40')
            ->set('form.dailyAmount', '1.5')
            ->call('addReason', 'observation', $observation->uuid)
            ->set('form.goal', 'diabetes_care')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showDrawer', false)
            ->assertDispatched('care-plan-activity-updated')
            ->assertSee(__('care-plan.activity_draft_saved'));

        Http::assertSent(static fn(Request $request): bool => $request['medical_program_id'] === self::PROGRAM
            && $request['innm_name'] === 'Амоксицилін'
            && $request['care_plan_activity_allowed'] === 'true');

        $activity = $this->activityOf($carePlan);
        $detail = Repository::carePlanActivity()->getResource($activity)['detail'];
        $this->assertSame('draft', $activity->status);
        $this->assertSame('medication_request', $detail['kind']);
        $this->assertSame(self::MEDICATION, data_get($detail, 'productReference.identifier.value'));
        $this->assertSame('medication', data_get($detail, 'productReference.identifier.type.coding.0.code'));
        $this->assertSame(self::PROGRAM, data_get($detail, 'program.identifier.value'));

        foreach (['quantity' => 40, 'dailyAmount' => 1.5] as $field => $value) {
            $this->assertEquals($value, $detail[$field]['value']);
            $this->assertSame('MEDICATION_UNIT', $detail[$field]['system']);
            $this->assertSame('PILL', $detail[$field]['code']);
        }

        $this->assertSame($observation->uuid, data_get($detail, 'reasonReference.0.identifier.value'));
        $this->assertSame('diabetes_care', data_get($detail, 'goal.0.coding.0.code'));
    }

    public function test_medications_without_a_program_are_searched_under_the_default_one(): void
    {
        $this->create($this->addCarePlan())
            ->set('medicationQuery', 'Ам')
            ->call('searchMedications')
            ->assertSee(__('medication-requests.query_too_short'))
            ->set('medicationQuery', 'Амоксицилін')
            ->call('searchMedications');

        Http::assertSentCount(1);
        Http::assertSent(static fn(Request $request): bool => $request['medical_program_id'] === MedicationProgramPicker::DEFAULT_ID);
    }

    public function test_stored_draft_is_opened_with_the_limits_from_ehealth_and_signed_after_changes(): void
    {
        $carePlan = $this->addCarePlan();
        $this->request($carePlan)->set('form.dailyAmount', 2)->call('save')->assertHasNoErrors();
        $activity = $this->activityOf($carePlan);

        $this->open($carePlan)
            ->dispatch('edit-care-plan-medication-activity', activityId: $activity->id)
            ->assertSet('showDrawer', true)
            ->assertSet('medication.name', 'Амоксицилін 500 мг')
            ->assertSet('form.programId', MedicationProgramPicker::DEFAULT_ID)
            ->assertSet('form.quantity', 20.0)
            ->assertSet('form.dailyAmount', 2.0)
            ->set('form.quantity', 60)
            ->call('prepareSignature')
            ->assertHasNoErrors()
            ->assertDispatched('sign-care-plan-activity', activityId: $activity->id);

        $stored = $this->activityOf($carePlan);
        $this->assertSame($activity->uuid, $stored->uuid);
        $this->assertEquals(60, $stored->quantityQuantity->value);
        Http::assertSent(static fn(Request $request): bool => ($request->data()['innm_dosage_id'] ?? null) === self::MEDICATION);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string  $field
     */
    #[DataProvider('invalidDrafts')]
    public function test_invalid_draft_is_not_stored(array $values, string $field): void
    {
        $carePlan = $this->addCarePlan();

        $this->request($carePlan)
            ->set('form.dailyAmount', 1)
            ->set($values)
            ->call('save')
            ->assertHasErrors($field);

        $this->assertSame(0, $carePlan->activities()->count());
    }

    public static function invalidDrafts(): array
    {
        return [
            'no quantity' => [['form.quantity' => ''], 'form.quantity'],
            'part of a package' => [['form.quantity' => 30], 'form.quantity'],
            'no daily amount' => [['form.dailyAmount' => ''], 'form.dailyAmount'],
            'zero daily amount' => [['form.dailyAmount' => 0], 'form.dailyAmount'],
            'no period' => [['form.startedAt' => '', 'form.endedAt' => ''], 'form.startedAt'],
            'no program' => [['form.programId' => ''], 'form.programId'],
            'another program without its medication' => [['form.programId' => self::PROGRAM], 'form.productId'],
        ];
    }

    public function test_programs_of_other_employee_types_and_kinds_are_not_offered(): void
    {
        $this->cachePrograms(['employee_types_to_create_request' => ['PHARMACIST']]);
        $component = $this->create($this->addCarePlan());

        $this->assertSame([MedicationProgramPicker::DEFAULT_ID], array_keys($component->instance()->programs()));
    }

    public function test_program_has_to_cover_the_providing_conditions_of_the_care_plan(): void
    {
        $this->cachePrograms(['providing_conditions_allowed' => ['INPATIENT']]);
        $carePlan = $this->addCarePlan();

        $this->request($carePlan, self::PROGRAM)
            ->set('form.dailyAmount', 1)
            ->call('save')
            ->assertHasErrors('form.programId');
        $this->assertSame(0, $carePlan->activities()->count());
    }

    public function test_draft_is_not_stored_while_its_medication_can_not_be_checked(): void
    {
        $carePlan = $this->addCarePlan();
        $this->request($carePlan)->set('form.dailyAmount', 1)->call('save')->assertHasNoErrors();
        $activity = $this->activityOf($carePlan);
        $this->answer([]);

        $this->open($carePlan)
            ->dispatch('edit-care-plan-medication-activity', activityId: $activity->id)
            ->assertSet('showDrawer', true)
            ->assertSee(__('care-plan.medication_not_available_for_program'))
            ->set('form.quantity', 40)
            ->call('save')
            ->assertHasErrors('form.productId');

        $this->assertEquals(20, $this->activityOf($carePlan)->quantityQuantity->value);
    }

    public function test_malformed_response_is_not_shown_as_medications(): void
    {
        $this->answer([['id' => self::MEDICATION, 'name' => 'Без складу']]);

        $this->create($this->addCarePlan())
            ->set('medicationQuery', 'Амоксицилін')
            ->call('searchMedications')
            ->assertSet('foundMedications', [])
            ->assertSee(__('medication-requests.medications_unavailable'));
    }

    public function test_pages_of_the_care_plan_offer_the_drawer(): void
    {
        $carePlan = $this->addCarePlan();
        $this->request($carePlan)->set('form.dailyAmount', 1)->call('save')->assertHasNoErrors();
        $activity = $this->activityOf($carePlan);
        $edit = '$dispatch(\'edit-care-plan-medication-activity\', { activityId: ' . $activity->id . ' })';

        Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan])
            ->assertSeeLivewire(CarePlanMedicationActivity::class)
            ->assertSeeHtml('$dispatch(\'create-care-plan-medication-activity\')')
            ->assertSeeHtml($edit);
        Livewire::test(CarePlanActivityShow::class, ['carePlan' => $carePlan, 'activity' => $activity])
            ->assertSeeLivewire(CarePlanMedicationActivity::class)
            ->assertSeeHtml($edit);
    }

    protected function open(CarePlan $carePlan): Testable
    {
        return Livewire::test(CarePlanMedicationActivity::class, ['carePlanId' => $carePlan->id]);
    }

    protected function create(CarePlan $carePlan): Testable
    {
        return $this->open($carePlan)->dispatch('create-care-plan-medication-activity');
    }

    protected function request(CarePlan $carePlan, string $programId = MedicationProgramPicker::DEFAULT_ID): Testable
    {
        return $this->create($carePlan)
            ->set('form.programId', $programId)
            ->set('medicationQuery', 'Амоксицилін')
            ->call('searchMedications')
            ->call('selectMedication', self::MEDICATION);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function cachePrograms(array $settings = []): void
    {
        $this->cacheDictionary(MedicalProgramDictionary::KEY, [
            [
                'id' => self::PROGRAM, 'name' => 'Доступні ліки', 'type' => 'MEDICATION', 'is_active' => true,
                'medical_program_settings' => $settings,
            ],
            [
                'id' => '85953838-1834-4ed6-8bf4-3f83057380ec', 'name' => 'Вироби', 'type' => 'DEVICE', 'is_active' => true,
                'medical_program_settings' => [],
            ],
        ]);
    }

    /**
     * Answer the search of medications.
     *
     * @param  list<array<string, mixed>>|null  $drugs
     */
    protected function answer(?array $drugs = null): void
    {
        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        $this->fakeEHealth(['*/drugs*' => Http::response($this->eHealthBody($drugs ?? [[
            'id' => self::MEDICATION,
            'name' => 'Амоксицилін 500 мг',
            'form' => 'TABLET',
            'ingredients' => [[
                'id' => 'd290f1ee-6c54-4b01-90e6-d701748f0851', 'name' => 'Амоксицилін', 'is_primary' => true,
                'dosage' => ['numerator_unit' => 'MG', 'numerator_value' => 500, 'denumerator_unit' => 'PILL', 'denumerator_value' => 1],
            ]],
            'packages' => [['package_qty' => 20, 'package_min_qty' => 20]],
        ]]))]);

        $factory = Http::getFacadeRoot();
        $api = new DrugApi($factory);
        $api->stub((fn() => $this->stubCallbacks)->call($factory));
        $this->instance(DrugApi::class, $api);
    }
}
