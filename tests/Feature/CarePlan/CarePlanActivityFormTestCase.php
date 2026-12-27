<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Livewire\CarePlan\Activity\Forms\CarePlanActivityDraftForm;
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
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\TestCase;

/**
 * Care plans, observations and cached dictionaries for the drawers of activity drafts.
 */
abstract class CarePlanActivityFormTestCase extends TestCase
{
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;
    use MocksBasicDictionaries;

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

        $fixture = $this->compositionFixture(scopes: ['care_plan:read', 'care_plan:write']);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->user = $fixture['user'];
        $this->actingAs($this->user, 'ehealth');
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

    protected function cacheDictionary(string $key, array $values): void
    {
        Cache::put($key, $values, now()->addDay());
        Cache::put($key . ':fresh', true, now()->addDay());
    }
}
