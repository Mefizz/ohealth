<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use Tests\Concerns\CreatesFhirCarePlans;
use Tests\TestCase;
use App\Repositories\CarePlanRepository;
use App\Repositories\CarePlanActivityRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class CarePlanFhirPersistenceTest extends TestCase
{
    use CreatesFhirCarePlans;
    use DatabaseTransactions {
        beginDatabaseTransaction as beginIsolatedDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('testing', DB::connection()->getDatabaseName());
        // A private transactional schema keeps the install/update contract independent
        // of the ordinary CI schema, without dropping or modifying existing tables.
        $schemaName = 'care_plan_contract_'.bin2hex(random_bytes(8));
        config(['database.connections.pgsql.search_path' => $schemaName]);
        DB::purge('pgsql');
        $this->beginIsolatedDatabaseTransaction();
        DB::statement('CREATE SCHEMA "'.$schemaName.'"');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', DB::connection()->getDatabaseName());
        $this->assertFalse(Schema::hasTable('care_plans'), 'The private contract schema must be empty. Existing tables are never dropped.');
        Http::preventStrayRequests();
        foreach (['persons', 'legal_entities', 'employees', 'encounters'] as $name) {
            Schema::create($name, static function (Blueprint $table) use ($name): void {
                $table->id();
                $table->uuid('uuid')->nullable();
                if ($name === 'employees') {
                    $table->unsignedBigInteger('legal_entity_id');
                }
            });
        }
        Schema::create('identifiers', static function (Blueprint $table): void {
            $table->id();
            $table->string('value');
            $table->string('display_value')->nullable();
            $table->timestamps();
        });
        Schema::create('codeable_concepts', static function (Blueprint $table): void {
            $table->id();
            $table->text('text')->nullable();
            $table->nullableMorphs('codeable_conceptable');
            $table->timestamps();
        });
        foreach (['2025_12_10_000052_create_codings_table.php', '2025_12_10_000066_create_periods_table.php', '2025_12_10_000072_create_quantities_table.php', '2026_04_16_000000_create_care_plans_full.php', '2026_06_10_170245_add_ehealth_jobs_table.php', '2026_06_12_094307_create_ehealth_links_table.php'] as $file) {
            (require database_path('migrations/install/'.$file))->up();
        }
        (require database_path('migrations/update/0_1/2026_10_19_081226_complete_care_plan_fhir_storage.php'))->up();
        DB::table('persons')->insert(['id' => 1]);
        DB::table('legal_entities')->insert(['id' => 1]);
    }

    public function test_full_resources_survive_sql_round_trip_and_repeat_import_without_duplicates(): void
    {
        $planResource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);
        $activityResource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/activity.json')), true, flags: JSON_THROW_ON_ERROR);
        $activityResource['carePlan']['displayValue'] = 'Synthetic parent';
        $activityResource['carePlan']['identifier']['type']['coding'][] = ['system' => 'synthetic/parent', 'code' => 'SECOND'];
        $activityResource['detail']['reasonCode'][0]['coding'][] = ['system' => 'synthetic/second', 'code' => 'SECOND'];
        $planResource['subject'] = $planResource['author'];
        $plans = app(CarePlanRepository::class);
        $activities = app(CarePlanActivityRepository::class);
        $plan = $this->storeCarePlan($planResource, 1, 1);
        $activity = $this->storeCarePlanActivity($activityResource, $plan);
        $counts = $this->primitiveCounts();

        $this->storeCarePlan($planResource, 1, 1);
        $this->storeCarePlanActivity($activityResource, $plan);
        $actualPlan = $this->storedCarePlanResource($plan->id);
        $actualActivity = $this->storedActivityResource($activity->id);

        $this->assertSame($counts, $this->primitiveCounts());
        $this->assertSame($planResource['period'], $actualPlan['period']);
        $this->assertSame($planResource['category'], $actualPlan['category']);
        $this->assertEquals($planResource['subject'], $actualPlan['subject']);
        $this->assertEquals($planResource['supportingInfo'], $actualPlan['supportingInfo']);
        $this->assertEquals($activityResource['author'], $actualActivity['author']);
        $this->assertEquals($activityResource['carePlan'], $actualActivity['carePlan']);
        $this->assertSame($activityResource['detail']['reasonCode'], $actualActivity['detail']['reasonCode']);
        $this->assertSame($activityResource['detail']['goal'], $actualActivity['detail']['goal']);
        $this->assertSame(1.2345, $actualActivity['detail']['quantity']['value']);
        $this->assertEquals(0, $actualActivity['detail']['remainingQuantity']['value']);
        $this->assertFalse($actualActivity['detail']['doNotPerform']);
        $this->assertArrayNotHasKey('userSelected', $actualActivity['detail']['reasonCode'][0]['coding'][1]);
        $this->assertNull($plan->authorId, 'An unknown remote author is preserved as a reference, not replaced by another employee.');
        $this->assertSame($activityResource['detail']['scheduledPeriod'], $actualActivity['detail']['scheduledPeriod']);
    }

    public function test_clearing_a_collection_removes_its_links(): void
    {
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);
        $repository = app(CarePlanRepository::class);
        $plan = $this->storeCarePlan($resource, 1, 1);
        $resource['supportingInfo'] = [];
        $this->storeCarePlan($resource, 1, 1);

        $this->assertSame([], $this->storedCarePlanResource($plan->id)['supportingInfo']);
    }

    public function test_the_same_remote_plan_can_be_cached_separately_for_two_legal_entities(): void
    {
        DB::table('legal_entities')->insert(['id' => 2]);
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);
        $repository = app(CarePlanRepository::class);
        $first = $this->storeCarePlan($resource, 1, 1);
        $second = $this->storeCarePlan($resource, 1, 2);

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame($resource['id'], $this->storedCarePlanResource($second->id)['id']);
        $this->assertSame(2, DB::table('care_plans')->count());
    }

    public function test_over_precision_quantity_is_stored_with_ten_decimals(): void
    {
        $plan = $this->storeCarePlan(json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR), 1, 1);
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/activity.json')), true, flags: JSON_THROW_ON_ERROR);
        $resource['detail']['quantity']['value'] = 1.12345678904;

        $activity = $this->storeCarePlanActivity($resource, $plan);

        $this->assertSame(1.123456789, (float) DB::table('quantities')->where('id', $activity->quantityQuantity->id)->value('value'));
    }

    private function primitiveCounts(): array
    {
        $counts = [];
        foreach (['identifiers', 'codeable_concepts', 'codings', 'periods', 'quantities'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    public function test_empty_kind_resolves_the_saved_concept_without_prior_eager_loading(): void
    {
        $plan = $this->storeCarePlan(json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true), 1, 1);
        $resource = json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/activity.json')), true);
        $activity = $this->storeCarePlanActivity($resource, $plan);
        $concept = \App\Repositories\MedicalEvents\Repository::codeableConcept()->store(['coding' => [['system' => 'eHealth/care_plan_activity_kind', 'code' => 'ServiceRequest']]]);
        $activity->forceFill(['kind' => '', 'kindId' => $concept->id])->save();
        $fresh = $activity->fresh();
        $this->assertFalse($fresh->relationLoaded('kindConcept'));
        $fresh->preventsLazyLoading = true;
        $this->assertSame('service_request', $fresh->resolvedKind());
        $this->assertSame('service_request', $fresh->resolvedKind());
    }

}
