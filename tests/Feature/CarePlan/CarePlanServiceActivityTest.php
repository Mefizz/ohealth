<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Livewire\CarePlan\Activity\CarePlanServiceActivity;
use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityDraftForm;
use App\Livewire\CarePlan\Activity\Show\CarePlanActivityShow;
use App\Livewire\CarePlan\CarePlanShow;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\Observation;
use App\Models\Person\Person;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\TestCase;

class CarePlanServiceActivityTest extends TestCase
{
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

    protected const string SERVICE = '4fbe6a29-5ffb-4bde-be83-7c968ee12e25';

    protected const string GROUP = '7f3f8e25-35e2-4a0c-9f2c-1f7d1d3a0b21';

    protected const string FORBIDDEN_GROUP = '0b0f4c3e-0b63-4b6f-8f4e-2ad0b4d1c0aa';

    protected const string PROGRAM = '1318eabc-1a1a-42f6-8450-61e11c19eede';

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('uk');
        Http::preventStrayRequests();
        Bus::fake();
        $this->withoutVite();
        $this->travelTo('2026-12-10 10:00:00');
        $this->mockBasicDictionaries([
            CarePlanActivityDraftForm::GOAL_DICTIONARY => ['diabetes_care' => 'Контроль діабету'],
            'SERVICE_CATEGORY' => ['procedure' => 'Процедури'],
        ]);
        $this->cacheDictionary(ServiceDictionary::KEY, [
            [
                'id' => self::GROUP, 'code' => 'GROUP', 'name' => 'Група послуг', 'is_active' => true, 'request_allowed' => true,
                'services' => [[
                    'id' => self::SERVICE, 'code' => 'A01001', 'name' => 'Консультація', 'category' => 'procedure',
                    'is_active' => true, 'request_allowed' => true,
                ]],
            ],
            [
                'id' => self::FORBIDDEN_GROUP, 'code' => 'CLOSED', 'name' => 'Недоступна група', 'is_active' => true,
                'request_allowed' => false, 'services' => [],
            ],
        ]);
        $this->cacheProgram();

        $fixture = $this->compositionFixture(scopes: ['care_plan:read', 'care_plan:write']);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->user = $fixture['user'];
        $this->actingAs($this->user, 'ehealth');
    }

    public function test_new_activity_is_stored_as_a_draft_with_every_field(): void
    {
        $carePlan = $this->addCarePlan();
        $observation = $this->addObservation($carePlan);

        $this->create($carePlan)
            ->assertSet('showDrawer', true)
            ->assertSet('form.startedAt', '10.12.2026')
            ->assertSet('form.endedAt', '20.12.2026')
            ->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE, 'name' => 'Untrusted label'])
            ->assertSet('serviceName', 'A01001 Консультація')
            ->call('addReason', 'observation', $observation->uuid)
            ->call('addReason', 'observation', $observation->uuid)
            ->set('form.programId', self::PROGRAM)
            ->set('form.quantity', '45')
            ->set('form.quantityCode', 'MINUTE')
            ->set('form.goal', 'diabetes_care')
            ->set('form.description', 'Опис призначення')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('showDrawer', false)
            ->assertDispatched('care-plan-activity-updated')
            ->assertNotDispatched('sign-care-plan-activity')
            ->assertSee(__('care-plan.activity_draft_saved'));

        $activity = $this->activityOf($carePlan);
        $detail = Repository::carePlanActivity()->getResource($activity)['detail'];
        $this->assertSame('draft', $activity->status);
        $this->assertSame($this->employee->id, $activity->authorId);
        $this->assertSame([$this->employee->uuid], $activity->authorReferences->pluck('value')->all());
        $this->assertSame($carePlan->uuid, $activity->carePlanReference->value);
        $this->assertSame('service_request', $detail['kind']);
        $this->assertSame(self::SERVICE, data_get($detail, 'productReference.identifier.value'));
        $this->assertSame('service', data_get($detail, 'productReference.identifier.type.coding.0.code'));
        $this->assertSame(self::PROGRAM, data_get($detail, 'program.identifier.value'));
        $this->assertEquals(45, $detail['quantity']['value']);
        $this->assertSame('SERVICE_UNIT', $detail['quantity']['system']);
        $this->assertSame('MINUTE', $detail['quantity']['code']);
        $this->assertSame('diabetes_care', data_get($detail, 'goal.0.coding.0.code'));
        $this->assertSame('Опис призначення', $detail['description']);
        $this->assertCount(1, $detail['reasonReference']);
        $this->assertSame($observation->uuid, data_get($detail, 'reasonReference.0.identifier.value'));
        $this->assertSame('observation', data_get($detail, 'reasonReference.0.identifier.type.coding.0.code'));
        $this->assertSame('2026-12-09 22:00:00+00', $activity->scheduledPeriod->getRawOriginal('start'));
        $this->assertSame('2026-12-20 21:59:59+00', $activity->scheduledPeriod->getRawOriginal('end'));
    }

    public function test_stored_draft_is_changed_without_replacing_it_and_handed_over_to_the_signing(): void
    {
        $carePlan = $this->addCarePlan();
        $this->create($carePlan)
            ->dispatch('care-plan-service-selected', service: ['id' => self::GROUP])
            ->set('form.quantity', 3)
            ->set('form.goal', 'diabetes_care')
            ->call('save')
            ->assertHasNoErrors();
        $activity = $this->activityOf($carePlan);

        $component = $this->open($carePlan)
            ->dispatch('edit-care-plan-service-activity', activityId: $activity->id)
            ->assertSet('showDrawer', true)
            ->assertSet('serviceName', 'GROUP Група послуг')
            ->assertSet('form.uuid', $activity->uuid)
            ->assertSet('form.productType', 'service_group')
            ->assertSet('form.quantity', 3)
            ->assertSet('form.quantityCode', 'PIECE')
            ->assertSet('form.goal', 'diabetes_care')
            ->assertSet('form.startedAt', '10.12.2026')
            ->assertSet('form.endedAt', '20.12.2026')
            ->set('form.description', 'Уточнено')
            ->set('form.goal', '')
            ->call('prepareSignature')
            ->assertHasNoErrors()
            ->assertSet('showDrawer', false)
            ->assertDispatched('sign-care-plan-activity', activityId: $activity->id);

        $stored = $this->activityOf($carePlan);
        $this->assertSame($activity->id, $stored->id);
        $this->assertSame($activity->uuid, $stored->uuid);
        $this->assertSame($activity->authorId, $stored->authorId);
        $this->assertSame('Уточнено', $stored->description);
        $this->assertCount(0, $stored->goalConcepts);

        $component->dispatch('create-care-plan-service-activity')
            ->assertSet('activityId', null)
            ->assertSet('serviceName', '')
            ->assertSet('form.description', '')
            ->assertSet('form.productId', '');
        $this->assertNotSame($activity->uuid, $component->get('form.uuid'));
    }

    public function test_service_that_can_not_be_requested_is_not_selected(): void
    {
        $this->create($this->addCarePlan())
            ->dispatch('care-plan-service-selected', service: ['id' => self::FORBIDDEN_GROUP])
            ->assertSet('form.productId', '')
            ->assertSee(__('care-plan.service_selection_unavailable'))
            ->call('save')
            ->assertHasErrors('form.productId');
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  string  $field
     * @param  string|null  $message
     */
    #[DataProvider('invalidDrafts')]
    public function test_invalid_draft_is_not_stored(array $values, string $field, ?string $message = null): void
    {
        $carePlan = $this->addCarePlan(['period_start' => '2026-12-01', 'period_end' => '2026-12-25']);

        $component = $this->create($carePlan)
            ->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE])
            ->set($values)
            ->call('save')
            ->assertHasErrors($field);

        if ($message !== null) {
            $component->assertSee(__($message));
        }

        $this->assertSame(0, $carePlan->activities()->count());
    }

    public static function invalidDrafts(): array
    {
        return [
            'zero quantity' => [['form.quantity' => 0], 'form.quantity'],
            'fractional quantity' => [['form.quantity' => '1.5'], 'form.quantity'],
            'unknown unit' => [['form.quantityCode' => 'INVALID'], 'form.quantityCode'],
            'no quantity under a program' => [['form.programId' => self::PROGRAM, 'form.quantity' => ''], 'form.quantity'],
            'no period under a program' => [['form.programId' => self::PROGRAM, 'form.startedAt' => '', 'form.endedAt' => ''], 'form.startedAt'],
            'only the first date' => [['form.endedAt' => ''], 'form.endedAt'],
            'end before the start' => [['form.endedAt' => '09.12.2026'], 'form.endedAt', 'care-plan.activity_period_end_before_start'],
            'start before the plan' => [['form.startedAt' => '30.11.2026'], 'form.startedAt', 'care-plan.activity_period_before_plan_start'],
            'end after the plan' => [['form.endedAt' => '26.12.2026'], 'form.endedAt', 'care-plan.activity_period_after_plan_end'],
            'unknown goal' => [['form.goal' => 'unknown'], 'form.goal'],
            'unknown program' => [['form.programId' => self::GROUP], 'form.programId'],
        ];
    }

    public function test_default_period_and_the_stored_one_stay_within_the_care_plan(): void
    {
        $carePlan = $this->addCarePlan(['period_start' => '2026-12-12T09:30:00+02:00', 'period_end' => '2026-12-15T18:00:00+02:00']);

        $this->create($carePlan)
            ->assertSet('form.startedAt', '12.12.2026')
            ->assertSet('form.endedAt', '15.12.2026')
            ->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE])
            ->call('save')
            ->assertHasNoErrors();

        $period = $this->activityOf($carePlan)->scheduledPeriod;
        $this->assertSame('2026-12-12 07:30:00+00', $period->getRawOriginal('start'));
        $this->assertSame('2026-12-15 16:00:00+00', $period->getRawOriginal('end'));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  string|null  $error
     */
    #[DataProvider('programSettings')]
    public function test_program_has_to_cover_the_care_plan(array $settings, ?string $error): void
    {
        $this->cacheProgram($settings);
        $carePlan = $this->addCarePlan();
        $carePlan->update(['addresses' => [['coding' => [['system' => 'eHealth/ICD10_AM/condition_codes', 'code' => 'E11.9']]]]]);

        $component = $this->create($carePlan)
            ->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE])
            ->set('form.programId', self::PROGRAM)
            ->call('save');

        $error === null ? $component->assertHasNoErrors() : $component->assertHasErrors('form.programId')->assertSee($error);
        $this->assertSame($error === null ? 1 : 0, $carePlan->activities()->count());
    }

    public static function programSettings(): array
    {
        return [
            'covered' => [['providing_conditions_allowed' => ['OUTPATIENT'], 'conditions_icd10_am_allowed' => ['E11.9']], null],
            'other providing conditions' => [['providing_conditions_allowed' => ['INPATIENT']], 'INPATIENT'],
            'other diagnoses' => [['conditions_icd10_am_allowed' => ['J45.0']], 'Діагнози плану лікування не відповідають'],
        ];
    }

    public function test_program_of_other_specialities_is_not_offered(): void
    {
        $this->cacheProgram(['speciality_types_care_plan_activity_allowed' => ['OTHER_SPECIALITY']]);

        $this->create($this->addCarePlan())
            ->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE])
            ->assertDontSee('Програма послуг')
            ->set('form.programId', self::PROGRAM)
            ->call('save')
            ->assertHasErrors('form.programId');
    }

    public function test_rehabilitation_activity_requires_an_observation_of_the_episode(): void
    {
        $carePlan = $this->addCarePlan(['category' => 'CLASS 23']);
        $other = $this->addObservation($carePlan, isOfEpisode: false);
        $observation = $this->addObservation($carePlan);

        $component = $this->create($carePlan)
            ->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE])
            ->call('save')
            ->assertHasErrors('form.reasonReference')
            ->assertSee(__('care-plan.rehab_reason_reference_required'))
            ->call('addReason', 'observation', $other->uuid)
            ->call('save')
            ->assertHasErrors('form.reasonReference');
        $this->assertSame(0, $carePlan->activities()->count());

        $component->call('removeReason', $other->uuid)
            ->call('addReason', 'observation', $observation->uuid)
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame([$observation->uuid], $this->activityOf($carePlan)->reasonReferences->pluck('value')->all());
    }

    public function test_medical_record_of_another_patient_is_not_added_to_the_grounds(): void
    {
        $this->create($this->addCarePlan())
            ->call('addReason', 'observation', (string) Str::uuid())
            ->call('addReason', 'encounter', (string) Str::uuid())
            ->assertSet('form.reasonReference', []);
    }

    public function test_product_can_not_be_set_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->create($this->addCarePlan())->set('form.productId', self::FORBIDDEN_GROUP);
    }

    public function test_activity_is_not_added_without_an_approval_of_the_patient(): void
    {
        $this->create($this->addCarePlan(isApproved: false))
            ->assertSet('showDrawer', false)
            ->assertSee(__('care-plan.activity_draft_unavailable'));
    }

    public function test_activity_is_not_stored_after_the_care_plan_is_completed(): void
    {
        $carePlan = $this->addCarePlan();
        $component = $this->create($carePlan)->dispatch('care-plan-service-selected', service: ['id' => self::SERVICE]);
        $carePlan->update(['status' => 'completed']);

        $component->call('save')
            ->assertSee(__('care-plan.activity_draft_unavailable'))
            ->assertNotDispatched('sign-care-plan-activity');
        $this->assertSame(0, $carePlan->activities()->count());
    }

    public function test_signed_activity_and_a_draft_of_another_kind_are_not_opened(): void
    {
        $carePlan = $this->addCarePlan();
        $signed = $this->createFhirCarePlanActivity(['care_plan_id' => $carePlan->id, 'author_id' => $this->employee->id, 'status' => 'scheduled']);
        $device = $this->createFhirCarePlanActivity(['care_plan_id' => $carePlan->id, 'author_id' => $this->employee->id, 'kind' => 'device_request']);

        foreach ([$signed, $device] as $activity) {
            $this->open($carePlan)
                ->dispatch('edit-care-plan-service-activity', activityId: $activity->id)
                ->assertSet('showDrawer', false)
                ->assertSet('activityId', null);
        }
    }

    public function test_pages_of_the_care_plan_offer_the_drawer(): void
    {
        $carePlan = $this->addCarePlan();
        $activity = $this->createFhirCarePlanActivity([
            'care_plan_id' => $carePlan->id, 'author_id' => $this->employee->id, 'product_reference' => self::SERVICE,
        ]);
        $edit = '$dispatch(\'edit-care-plan-service-activity\', { activityId: ' . $activity->id . ' })';

        Livewire::test(CarePlanShow::class, ['carePlan' => $carePlan])
            ->assertSeeLivewire(CarePlanServiceActivity::class)
            ->assertSeeHtml('$dispatch(\'create-care-plan-service-activity\')')
            ->assertSeeHtml($edit);
        Livewire::test(CarePlanActivityShow::class, ['carePlan' => $carePlan, 'activity' => $activity])
            ->assertSeeLivewire(CarePlanServiceActivity::class)
            ->assertSeeHtml($edit);
    }

    protected function open(CarePlan $carePlan): Testable
    {
        return Livewire::test(CarePlanServiceActivity::class, ['carePlanId' => $carePlan->id]);
    }

    protected function create(CarePlan $carePlan): Testable
    {
        return $this->open($carePlan)->dispatch('create-care-plan-service-activity');
    }

    protected function activityOf(CarePlan $carePlan): CarePlanActivity
    {
        return CarePlanActivity::whereCarePlanId($carePlan->id)->sole();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  bool  $isApproved
     * @return CarePlan
     */
    protected function addCarePlan(array $attributes = [], bool $isApproved = true): CarePlan
    {
        $carePlan = $this->createFhirCarePlan([
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->legalEntity->id,
            'status' => 'active',
            ...$attributes,
        ]);

        if ($isApproved) {
            $this->grantCarePlanWriteApproval($carePlan, $this->employee);
        }

        return $carePlan;
    }

    /**
     * Add a rehabilitation observation of the patient made in the episode of the care plan or in another one.
     *
     * @param  CarePlan  $carePlan
     * @param  bool  $isOfEpisode
     * @return Observation
     */
    protected function addObservation(CarePlan $carePlan, bool $isOfEpisode = true): Observation
    {
        $encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => 'finished',
            'episode_id' => Identifier::create(['value' => (string) Str::uuid()])->id,
            'class_id' => MedicalEventsRepository::coding()->store(['system' => 'eHealth/encounter_classes', 'code' => 'AMB'])->id,
            'type_id' => $this->concept('eHealth/encounter_types', 'TEST'),
        ]);

        if ($isOfEpisode) {
            $carePlan->update(['encounter_id' => $encounter->id]);
        }

        $observation = Observation::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => 'valid',
            'context_id' => Identifier::create(['value' => $encounter->uuid])->id,
            'code_id' => $this->concept('eHealth/ICF/classifiers', 'b280'),
            'issued' => now(),
            'primary_source' => true,
        ]);
        $observation->categories()->attach($this->concept('eHealth/ICF/observation_categories', 'functions'));

        return $observation;
    }

    protected function concept(string $system, string $code): int
    {
        return MedicalEventsRepository::codeableConcept()->store(['coding' => [['system' => $system, 'code' => $code]]])->id;
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function cacheProgram(array $settings = []): void
    {
        $this->cacheDictionary(MedicalProgramDictionary::KEY, [[
            'id' => self::PROGRAM, 'name' => 'Програма послуг', 'type' => 'SERVICE', 'is_active' => true,
            'medical_program_settings' => $settings,
        ]]);
    }

    protected function cacheDictionary(string $key, array $values): void
    {
        Cache::put($key, $values, now()->addDay());
        Cache::put($key . ':fresh', true, now()->addDay());
    }
}
