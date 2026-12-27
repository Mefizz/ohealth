<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire\Encounter;

use App\Classes\eHealth\Api\Drug;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\User\Role;
use App\Livewire\CarePlan\CarePlanComponent;
use App\Livewire\CarePlan\Concerns\ManagesCarePlanActivities;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\User;
use App\Services\Dictionary\DictionaryManager;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class MedicationProgramFlowComparisonTest extends TestCase
{
    private Drug $drugApi;

    protected function setUp(): void
    {
        parent::setUp();

        $manager = Mockery::mock(DictionaryManager::class);
        $manager->shouldNotReceive('medicalPrograms');
        $this->instance(DictionaryManager::class, $manager);
        Http::preventStrayRequests();
        $this->drugApi = Mockery::mock(Drug::class);
        $this->instance(Drug::class, $this->drugApi);
    }

    private function expectDrugSearchForProgram(string $programId): void
    {
        $this->drugApi->shouldReceive('getMany')->once()
            ->with(Mockery::on(static fn (array $filters): bool => $filters['medical_program_id'] === $programId
                && $filters['innm_name'] === 'Metformin'))
            ->andReturn(new EHealthResponse(new Response(200, [], json_encode(['data' => [[
                'id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
                'name' => 'Metformin',
                'innm_name' => 'Metformin',
            ]]], JSON_THROW_ON_ERROR))));
    }

    public function test_care_plan_search_uses_default_program_without_a_program_selection(): void
    {
        $this->expectDrugSearchForProgram('1318eabc-1a1a-42f6-8450-61e11c19eede');
        $component = new CarePlanMedicationProgramHarness();
        $component->searchQuery = 'Metformin';

        $component->searchMedications();

        $this->assertCount(1, $component->searchResults);
        Http::assertNothingSent();
    }

    public function test_care_plan_search_honors_an_explicit_program(): void
    {
        $this->expectDrugSearchForProgram('11111111-2222-4333-8444-555555555555');
        $component = new CarePlanMedicationProgramHarness();
        $component->searchQuery = 'Metformin';
        $component->selectedProgram = '11111111-2222-4333-8444-555555555555';

        $component->searchMedications();

        $this->assertCount(1, $component->searchResults);
        Http::assertNothingSent();
    }

    public function test_care_plan_offers_only_programs_of_the_speciality(): void
    {
        $this->app->instance('legalEntity', new LegalEntity());
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getAttribute')->with('allowedRoles')->andReturn(collect(['SPECIALIST']));
        $user->shouldReceive('getMainSpeciality')->andReturn(collect(['CARDIOLOGY']));
        $user->shouldReceive('hasAllowedRole')->with(Role::SPECIALIST)->andReturn(true);
        Auth::shouldReceive('user')->andReturn($user);

        $programs = (new CarePlanMedicationProgramHarness())->filterProgramsForTest(collect([
            ['id' => 'allowed', 'name' => 'Allowed', 'type' => 'MEDICATION', 'is_active' => true, 'medical_program_settings' => ['speciality_types_request_allowed' => ['CARDIOLOGY'], 'speciality_types_care_plan_activity_allowed' => ['CARDIOLOGY']]],
            ['id' => 'other-speciality', 'name' => 'Other', 'type' => 'MEDICATION', 'is_active' => true, 'medical_program_settings' => ['speciality_types_request_allowed' => ['ENDOCRINOLOGY'], 'speciality_types_care_plan_activity_allowed' => ['ENDOCRINOLOGY']]],
        ]));

        $this->assertSame(['allowed'], $programs->pluck('id')->all());
    }
}

class CarePlanMedicationProgramHarness extends CarePlanComponent
{
    use ManagesCarePlanActivities;

    public function filterProgramsForTest(Collection $programs): Collection
    {
        return $this->filterMedicationPrograms($programs);
    }

    protected function renderCarePlan(): mixed
    {
        return null;
    }
}
