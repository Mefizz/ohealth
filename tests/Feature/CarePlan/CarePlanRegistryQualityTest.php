<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Approval as ApprovalApi;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Person\ApprovalStatus;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Livewire\CarePlan\CarePlanApprovals;
use App\Livewire\CarePlan\CarePlanIndex;
use App\Livewire\Person\Records\PatientCarePlans;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Approval;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Repositories\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\Feature\Composition\UsesCompositionDictionaries;
use Tests\TestCase;

class CarePlanRegistryQualityTest extends TestCase
{
    use CreatesFhirCarePlans;
    use CompositionTestFixtures;
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('uk');
        Http::preventStrayRequests();
    }

    public function test_both_lists_prioritize_complete_active_plans_and_allow_incomplete_records_to_be_found(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: ['care_plan:read']);
        $ids = [];
        foreach (['active', 'new', 'draft', 'on-hold', 'terminated'] as $status) {
            $resource = $this->resource();
            $resource['id'] = (string) Str::uuid();
            $resource['title'] = 'Full '.$status;
            $resource['status'] = $status;
            $ids[] = $this->storeCarePlan($resource, $person->id, $legalEntity->id)->id;
        }
        $partial = $this->storeCarePlan(array_replace($this->resource(), ['title' => 'Incomplete activity']), $person->id, $legalEntity->id);
        CarePlanActivity::forceCreate(['carePlanId' => $partial->id, 'uuid' => (string) Str::uuid(), 'status' => 'scheduled', 'kind' => 'medication_request']);
        $legacy = CarePlan::forceCreate([
            'uuid' => (string) Str::uuid(), 'personId' => $person->id, 'legalEntityId' => $legalEntity->id,
            'status' => 'active', 'title' => 'Summary only', 'created_at' => now()->addDay(),
        ]);
        $this->assertSame($ids, CarePlan::whereLegalEntityId($legalEntity->id)->filterByCompleteness('complete')->orderedForList()->get()->modelKeys());
        $all = CarePlan::wherePersonId($person->id)->orderedForList()->get()->modelKeys();
        $this->assertSame($ids, array_slice($all, 0, count($ids)));
        $this->assertEqualsCanonicalizing([$partial->id, $legacy->id], CarePlan::whereLegalEntityId($legalEntity->id)->filterByCompleteness('incomplete')->get()->modelKeys());

        foreach ([CarePlanIndex::class, PatientCarePlans::class] as $component) {
            Livewire::test($component, ['legalEntity' => $legalEntity, 'personId' => $person->id])
                ->assertSeeInOrder(['Full active', 'Full new', 'Full draft', 'Full on-hold'])
                ->assertDontSee('Full terminated')
                ->set('filterStatus', '')->call('search')
                ->assertSeeInOrder(['Full active', 'Full new', 'Full draft', 'Full on-hold', 'Full terminated'])
                ->assertDontSee('Summary only')->assertDontSee('Incomplete activity')
                ->set('filterCompleteness', 'incomplete')->assertSee('Summary only')->assertSee('Incomplete activity')->assertDontSee('Full active')
                ->set('filterCompleteness', 'all')->assertSee('Full active')->assertSee('Summary only')
                ->call('resetFilters')->assertSet('filterCompleteness', 'complete')->assertSet('filterStatus', 'current')
                ->assertDontSee('Summary only')->assertDontSee('Full terminated');
        }
        Http::assertNothingSent();
    }

    public function test_local_drafts_never_appear_as_requiring_remote_details_in_either_list(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: ['care_plan:read']);
        $drafts = [
            CarePlan::forceCreate([
                'personId' => $person->id, 'legalEntityId' => $legalEntity->id,
                'status' => 'draft', 'title' => 'Local draft draft',
            ]),
            $this->storeCarePlan(array_replace($this->resource(), [
                'status' => 'DRAFT', 'title' => 'Local draft DRAFT',
            ]), $person->id, $legalEntity->id),
        ];
        CarePlanActivity::forceCreate([
            'carePlanId' => $drafts[1]->id, 'uuid' => (string) Str::uuid(),
            'status' => 'scheduled', 'kind' => 'medication_request',
        ]);
        $incomplete = CarePlan::forceCreate([
            'personId' => $person->id, 'legalEntityId' => $legalEntity->id,
            'uuid' => (string) Str::uuid(), 'status' => 'active', 'title' => 'Needs remote details',
        ]);
        $this->assertEqualsCanonicalizing(array_map(static fn (CarePlan $plan): int => $plan->id, $drafts), CarePlan::whereLegalEntityId($legalEntity->id)->filterByCompleteness('complete')->orderedForList()->get()->modelKeys());
        $this->assertSame([$incomplete->id], CarePlan::whereLegalEntityId($legalEntity->id)->filterByCompleteness('incomplete')->get()->modelKeys());
        foreach ([CarePlanIndex::class, PatientCarePlans::class] as $component) {
            Livewire::test($component, ['legalEntity' => $legalEntity, 'personId' => $person->id])
                ->assertSee('Local draft draft')->assertSee('Local draft DRAFT')->assertDontSee('Needs remote details')
                ->set('filterCompleteness', 'incomplete')->assertSee('Needs remote details')
                ->assertDontSee('Local draft draft')->assertDontSee('Local draft DRAFT');
        }
        Http::assertNothingSent();
    }

    public function test_repeated_summary_refresh_updates_only_incomplete_records_without_duplicating_them(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: ['care_plan:read']);
        $repository = Repository::carePlan();
        $summary = ['id' => (string) Str::uuid(), 'title' => 'Short title', 'status' => 'active', 'requisition' => '1111'];
        $repository->syncSummaries($this->carePlanList([$summary]), $person->id, $legalEntity->id);
        $summary['status'] = 'terminated';
        $repository->syncSummaries($this->carePlanList([$summary]), $person->id, $legalEntity->id);
        $this->assertSame(1, CarePlan::wherePersonId($person->id)->count());
        $plan = CarePlan::whereUuid($summary['id'])->firstOrFail();
        $this->assertSame('terminated', $plan->status);
        $this->assertNull($plan->detailsSyncedAt);
    }

    public function test_uuid_titles_use_the_public_number_in_both_registries_without_changing_clinical_data(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: ['care_plan:read']);
        $repository = Repository::carePlan();
        $uuid = (string) Str::uuid();
        $repository->syncSummaries($this->carePlanList([
            ['id' => $uuid, 'title' => $uuid, 'status' => 'active', 'requisition' => '1234-5678-9012-3456'],
        ]), $person->id, $legalEntity->id);
        $resource = $this->resource();
        $resource['title'] = $resource['id'];
        $resource['requisition'] = '4321-8765-2109-6543';
        $plan = $this->storeCarePlan($resource, $person->id, $legalEntity->id);
        $displayTitles = CarePlan::wherePersonId($person->id)->get()->map(static fn(CarePlan $carePlan): string => $carePlan->displayTitle())->all();
        $expected = [
            __('care-plan.care_plan_with_number', ['number' => '1234-5678-9012-3456']),
            __('care-plan.care_plan_with_number', ['number' => '4321-8765-2109-6543']),
        ];
        $this->assertEqualsCanonicalizing($expected, $displayTitles);
        foreach ([CarePlanIndex::class, PatientCarePlans::class] as $component) {
            Livewire::test($component, ['legalEntity' => $legalEntity, 'personId' => $person->id])
                ->set('filterCompleteness', 'all')->assertSee($expected[0])->assertSee($expected[1]);
        }
        $this->assertSame($resource['id'], $this->storedCarePlanResource($plan)['title']);
        $this->assertSame($uuid, CarePlan::whereUuid($uuid)->firstOrFail()->title);
        $this->assertSame(__('care-plan.care_plan'), (new CarePlan(['title' => $uuid]))->displayTitle());
        $this->assertSame('Clinical title', (new CarePlan(['title' => 'Clinical title']))->displayTitle());
        Http::assertNothingSent();
    }

    public function test_period_is_shown_and_filtered_by_the_local_dates_in_both_lists(): void
    {
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: ['care_plan:read']);
        $resource = $this->resource();
        $resource['title'] = 'Local midnight';
        $resource['period'] = ['start' => '2026-11-09T22:00:00Z', 'end' => '2026-12-31T21:59:59Z'];
        $this->storeCarePlan($resource, $person->id, $legalEntity->id);

        foreach ([CarePlanIndex::class, PatientCarePlans::class] as $component) {
            Livewire::test($component, ['legalEntity' => $legalEntity, 'personId' => $person->id])
                ->assertSee('10.11.2026')->assertSee('31.12.2026')->assertDontSee('09.11.2026')
                ->set('filterStartDateRange', '10.11.2026')->set('filterEndDateRange', '31.12.2026')->call('search')
                ->assertSee('Local midnight')
                ->set('filterStartDateRange', '11.11.2026')->call('search')
                ->assertDontSee('Local midnight');
        }
    }

    public function test_only_care_plans_whose_period_has_not_ended_accept_requests(): void
    {
        $this->travelTo('2026-11-10 12:00:00');
        ['person' => $person, 'legalEntity' => $legalEntity] = $this->compositionFixture(scopes: ['care_plan:read']);
        $accepts = function (?string $end) use ($person, $legalEntity): bool {
            $resource = array_replace($this->resource(), ['id' => (string) Str::uuid(), 'status' => 'active']);
            $resource['period'] = ['start' => '2026-10-01T10:00:00Z', 'end' => $end];
            $carePlan = $this->storeCarePlan($resource, $person->id, $legalEntity->id);

            return CarePlan::whereKey($carePlan->id)->openForRequests()->exists();
        };

        $this->assertTrue($accepts(null));
        $this->assertTrue($accepts('2026-11-10T21:59:59Z'));
        $this->assertFalse($accepts('2026-11-09T21:59:59Z'));
    }

    public function test_recipient_can_revoke_without_care_plan_write_permission_and_sees_confirmed_result(): void
    {
        [$plan, $approval, $legalEntity] = $this->approvalContext(['care_plan:read', 'approval:cancel']);
        $api = Mockery::mock(ApprovalApi::class);
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->once()->andReturn(['id' => $approval->uuid, 'is_verified' => true]);
        $response->shouldReceive('getStatusCode')->once()->andReturn(201);
        $api->shouldReceive('cancelApproval')->once()->with($plan->person->uuid, $approval->uuid)->andReturn($response);
        $this->instance(ApprovalApi::class, $api);

        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $legalEntity, 'carePlan' => $plan])
            ->assertSee(__('care-plan.revoke_approval'))
            ->call('cancelApproval', $approval->uuid)->assertSee(__('care-plan.approval_cancelled'))
            ->assertDontSeeHtml('wire:click="cancelApproval')->assertDispatched('care-plan-approvals-changed');
        $this->assertSame(ApprovalStatus::TERMINATED->value, $approval->fresh()->status);
        $this->assertTrue($approval->fresh()->getAttribute('is_verified'));
        $this->assertFalse($approval->fresh()->expiresAt->isFuture());
    }

    public function test_previously_expired_approval_is_not_displayed_as_active(): void
    {
        [$plan, $approval, $legalEntity] = $this->approvalContext(['care_plan:read', 'approval:cancel']);
        $approval->update(['expires_at' => now()->subDay()]);
        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $legalEntity, 'carePlan' => $plan])
            ->assertSee(__('care-plan.no_approvals_found'))->assertDontSeeHtml('wire:click="cancelApproval');
        Http::assertNothingSent();
    }

    public function test_revocation_denial_has_visible_feedback_and_no_api_or_database_effects(): void
    {
        [$plan, $approval, $legalEntity] = $this->approvalContext(['care_plan:read']);
        $before = $approval->fresh()->getAttributes();
        $this->instance(ApprovalApi::class, Mockery::mock(ApprovalApi::class));
        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $legalEntity, 'carePlan' => $plan])
            ->call('cancelApproval', $approval->uuid)->assertSee(__('approval.messages.cancel_forbidden'))
            ->assertNotDispatched('care-plan-approvals-changed');
        $this->assertSame($before, $approval->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public function test_creator_without_recipient_access_or_declaration_cannot_revoke_another_employees_consent(): void
    {
        [$plan, $approval, $legalEntity] = $this->approvalContext(['care_plan:read', 'approval:cancel']);
        $recipient = Identifier::create(['value' => (string) Str::uuid()]);
        $approval->update(['created_by_id' => $approval->grantedToId, 'granted_to_id' => $recipient->id]);
        $before = $approval->fresh()->getAttributes();
        $this->instance(ApprovalApi::class, Mockery::mock(ApprovalApi::class));

        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $legalEntity, 'carePlan' => $plan])
            ->call('cancelApproval', $approval->uuid)->assertSee(__('approval.messages.cancel_forbidden'))
            ->assertNotDispatched('care-plan-approvals-changed');
        $this->assertSame($before, $approval->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    #[DataProvider('unconfirmedCancellations')]
    public function test_failed_or_pending_remote_revocation_preserves_the_existing_approval(bool $pending): void
    {
        [$plan, $approval, $legalEntity] = $this->approvalContext(['care_plan:read', 'approval:cancel']);
        $before = $approval->fresh()->getAttributes();
        session()->put(config('ehealth.api.oauth.bearer_token'), 'synthetic-token');
        Bus::fake();
        $response = Mockery::mock(EHealthResponse::class);
        $response->shouldReceive('validate')->andReturn(['links' => [['href' => '/api/jobs/test-cancel']]]);
        $response->shouldReceive('getStatusCode')->andReturn(202);
        $request = $this->mock(ApprovalApi::class)->shouldReceive('cancelApproval')->once();
        $pending
            ? $request->andReturn($response)
            : $request->andThrow(new EHealthValidationException(['error' => ['message' => 'Rejected cancellation']]));

        Livewire::test(CarePlanApprovals::class, ['legalEntity' => $legalEntity, 'carePlan' => $plan])
            ->call('cancelApproval', $approval->uuid)
            ->assertSee($pending ? __('care-plan.approval_cancel_processing') : 'Rejected cancellation')
            ->assertDontSee(__('care-plan.approval_cancelled'))->assertNotDispatched('care-plan-approvals-changed');
        $this->assertSame($before, $approval->fresh()->getAttributes());
    }

    public static function unconfirmedCancellations(): array
    {
        return ['pending' => [true], 'failed' => [false]];
    }

    private function resource(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/CarePlan/plan.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function approvalContext(array $scopes): array
    {
        ['person' => $person, 'legalEntity' => $legalEntity, 'employee' => $employee] = $this->compositionFixture(scopes: $scopes);
        $plan = $this->storeCarePlan($this->resource(), $person->id, $legalEntity->id);
        $this->assertTrue(auth()->user()->can('care_plan:read'));
        $this->assertTrue(auth()->user()->can('view', $plan));
        $recipient = Identifier::create(['value' => $employee->uuid]);
        $otherCreator = Identifier::create(['value' => (string) Str::uuid()]);
        $approval = Approval::create([
            'uuid' => (string) Str::uuid(), 'approvable_type' => $plan->getMorphClass(), 'approvable_id' => $plan->id,
            'granted_to_id' => $recipient->id, 'created_by_id' => $otherCreator->id,
            'granted_to_type' => 'employee',
            'status' => 'active', 'is_verified' => true, 'access_level' => 'write', 'expires_at' => now()->addDay(),
        ]);
        return [$plan, $approval, $legalEntity];
    }
}
