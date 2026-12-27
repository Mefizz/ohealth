<?php

declare(strict_types=1);

namespace Tests\Feature\Referral;

use App\Enums\Person\EncounterStatus;
use App\Enums\Person\ServiceRequestStatus;
use App\Livewire\ServiceRequestRequest\CarePlanServiceRequestRequest;
use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Models\Person\Person;
use App\Repositories\MedicalEvents\Repository as MedicalEventsRepository;
use App\Repositories\Repository;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\Dictionaries\ServiceDictionary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\CreatesFhirCarePlans;
use Tests\Feature\Composition\CompositionTestFixtures;
use Tests\TestCase;

class CarePlanServiceRequestRequestTest extends TestCase
{
    use CompositionTestFixtures;
    use CreatesFhirCarePlans;
    use DatabaseTransactions;

    protected LegalEntity $legalEntity;

    protected Person $person;

    protected Employee $employee;

    protected Encounter $encounter;

    protected CarePlan $carePlan;

    protected string $serviceId;

    protected string $groupId;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00+02:00'));

        $this->serviceId = (string) Str::uuid();
        $this->groupId = (string) Str::uuid();
        $this->cacheDictionary(MedicalProgramDictionary::KEY, []);
        $this->cacheDictionary(ServiceDictionary::KEY, [
            [
                'id' => $this->serviceId, 'code' => 'B34015', 'name' => 'Аналіз; вітамін B12',
                'category' => 'laboratory_procedure', 'is_active' => true, 'request_allowed' => true,
            ],
            [
                'id' => $this->groupId, 'code' => 'GROUP', 'name' => 'Група послуг',
                'is_active' => true, 'request_allowed' => true, 'services' => [],
            ],
        ]);
        Cache::forever(BasicDictionary::KEY, [...Cache::get(BasicDictionary::KEY, []), [
            'name' => 'SERVICE_REQUEST_PRIORITY',
            'values' => [
                ['code' => 'routine', 'description' => 'Планове', 'is_active' => true],
                ['code' => 'urgent', 'description' => 'Ургентне', 'is_active' => true],
            ],
        ], [
            'name' => 'eHealth/SNOMED/service_request_categories',
            'values' => [
                ['code' => 'laboratory_procedure', 'description' => 'Лабораторні дослідження', 'is_active' => true],
                ['code' => 'procedure', 'description' => 'Процедури', 'is_active' => true],
                ['code' => 'transfer_of_care', 'description' => 'Переведення', 'is_active' => true],
            ],
        ]]);

        $fixture = $this->compositionFixture(scopes: ['care_plan:write', 'service_request:write']);
        $this->legalEntity = $fixture['legalEntity'];
        $this->person = $fixture['person'];
        $this->employee = $fixture['employee'];
        $this->encounter = Encounter::create([
            'uuid' => (string) Str::uuid(),
            'person_id' => $this->person->id,
            'status' => EncounterStatus::FINISHED->value,
            'episode_id' => Identifier::create(['value' => (string) Str::uuid()])->id,
            'class_id' => Coding::create(['code' => 'AMB', 'system' => 'eHealth/encounter_classes'])->id,
            'type_id' => CodeableConcept::create()->id,
            'ehealth_inserted_at' => now(),
        ]);
        $this->carePlan = $this->createFhirCarePlan([
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->legalEntity->id,
            'encounter_id' => $this->encounter->id,
            'title' => 'План обстеження',
            'status' => 'active',
        ]);
        $this->actingAs($fixture['user']);
        $this->fakeEHealth(['*' => Http::response($this->eHealthBody([]))]);
    }

    public function test_activity_opens_the_drawer_filled_from_the_activity(): void
    {
        $activity = $this->activity();

        $this->drawer()
            ->call('open', $activity->id)
            ->assertSet('showDrawer', true)
            ->assertSet('activityId', $activity->id)
            ->assertSet('form.serviceId', $this->serviceId)
            ->assertSet('form.serviceType', 'service')
            ->assertSet('form.category', 'laboratory_procedure')
            ->assertSet('form.quantity', 1.0)
            ->assertSet('form.startedAt', '05.11.2026')
            ->assertSet('form.startTime', '12:30')
            ->assertSet('form.endedAt', '05.02.2027')
            ->assertSet('form.patientUuid', $this->person->uuid)
            ->assertSet('form.encounterUuid', $this->encounter->uuid)
            ->assertSet('form.requesterEmployeeUuid', $this->employee->uuid)
            ->assertSet('form.basedOn', [
                ['uuid' => $this->carePlan->uuid, 'type' => 'care_plan'],
                ['uuid' => $activity->uuid, 'type' => 'activity'],
            ])
            ->assertSet('remainingQuantity', 3.0)
            ->assertSee('Аналіз; вітамін B12');
    }

    public function test_scheduled_period_of_the_activity_keeps_its_time_in_kyiv(): void
    {
        config(['app.timezone' => 'Europe/Kyiv']);
        $activity = $this->activity();
        $resource = Repository::carePlanActivity()->getResource($activity);
        $resource['detail']['scheduledPeriod'] = ['start' => '2026-11-06T21:30:00Z', 'end' => '2026-11-20T21:59:59Z'];
        Repository::carePlanActivity()->storeResource($resource, $this->carePlan, $activity->id);

        $this->drawer()
            ->call('open', $activity->id)
            ->assertSet('form.startedAt', '06.11.2026')
            ->assertSet('form.startTime', '23:30')
            ->assertSet('form.endedAt', '20.11.2026')
            ->assertSet('form.endTime', '23:59');
    }

    public function test_draft_is_saved_locally_and_reopened_for_the_activity(): void
    {
        $activity = $this->activity();

        $component = $this->drawer()
            ->call('open', $activity->id)
            ->set('form.quantity', 2)
            ->set('form.note', 'Натщесерце')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('service-request-updated')
            ->assertSee(__('referrals.draft_saved'));

        $draft = ServiceRequestRequest::whereUuid($component->get('form.uuid'))->sole();
        $this->assertSame(ServiceRequestStatus::DRAFT->value, $draft->status);
        $this->assertSame('Натщесерце', $draft->note);
        $this->assertSame($activity->uuid, $draft->basedOn?->value);
        $this->assertSame($this->employee->id, $draft->employeeId);

        $this->drawer()
            ->call('open', $activity->id)
            ->assertSet('form.uuid', $draft->uuid)
            ->assertSet('form.quantity', 2.0)
            ->assertSet('form.note', 'Натщесерце')
            ->assertSet('remainingQuantity', 3.0)
            ->set('form.note', 'Змінено')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Змінено', $draft->fresh()->note);
        $this->assertSame(1, ServiceRequestRequest::wherePersonId($this->person->id)->count());
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), 'service_requests'));
    }

    public function test_quantity_above_the_remaining_quantity_of_the_activity_is_not_saved(): void
    {
        $activity = $this->activity();
        $issued = $this->drawer()->call('open', $activity->id)->set('form.quantity', 2)->call('save')->get('form.uuid');
        ServiceRequestRequest::whereUuid($issued)->update(['status' => ServiceRequestStatus::ACTIVE->value]);

        $this->drawer()
            ->call('open', $activity->id)
            ->assertSet('remainingQuantity', 1.0)
            ->set('form.quantity', 2)
            ->call('save')
            ->assertHasErrors('form.quantity');

        $this->assertSame(1, ServiceRequestRequest::wherePersonId($this->person->id)->count());
    }

    public function test_period_starting_in_the_past_is_not_saved(): void
    {
        $this->drawer()
            ->call('open', $this->activity()->id)
            ->set('form.startTime', '11:00')
            ->call('save')
            ->assertHasErrors('form.startTime')
            ->assertSee(__('errors.ehealth.messages.occurrence_start_in_past'))
            ->assertSet('showDrawer', true);

        $this->assertSame(0, ServiceRequestRequest::wherePersonId($this->person->id)->count());
    }

    public function test_signing_stores_the_draft_and_hands_it_over(): void
    {
        $component = $this->drawer()
            ->call('open', $this->activity()->id)
            ->call('prepareSignature')
            ->assertHasNoErrors()
            ->assertSet('showDrawer', false);

        $uuid = $component->get('form.uuid');
        $component->assertDispatched('sign-service-request-request', uuid: $uuid);
        $this->assertSame(ServiceRequestStatus::DRAFT->value, ServiceRequestRequest::whereUuid($uuid)->sole()->status);
    }

    public function test_group_of_services_requires_a_category_chosen_by_the_user(): void
    {
        $this->drawer()
            ->call('open', $this->activity(['product_reference' => $this->groupId, 'product_reference_type' => 'service_group'])->id)
            ->assertSet('form.serviceType', 'service_group')
            ->assertSet('form.category', '')
            ->assertSet('categories', ['laboratory_procedure' => 'Лабораторні дослідження', 'procedure' => 'Процедури'])
            ->call('save')
            ->assertHasErrors('form.category')
            ->set('form.category', 'procedure')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_activity_that_cannot_get_a_service_request_is_not_opened(): void
    {
        $otherPlan = $this->createFhirCarePlan([
            'person_id' => $this->person->id,
            'author_id' => $this->employee->id,
            'legal_entity_id' => $this->legalEntity->id,
            'status' => 'active',
        ]);

        $this->drawer()
            ->call('open', $this->activity(['care_plan_id' => $otherPlan->id])->id)
            ->assertSet('showDrawer', false)
            ->assertSee(__('care-plan.document_context_unavailable'))
            ->call('open', $this->activity(['status' => 'completed'])->id)
            ->assertSet('showDrawer', false)
            ->assertSee(__('care-plan.referral_activity_unavailable'))
            ->call('open', $this->activity(['kind' => 'medication_request'])->id)
            ->assertSet('showDrawer', false)
            ->assertSee(__('care-plan.referral_wrong_activity_kind'));
    }

    public function test_draft_that_is_no_longer_a_draft_is_not_changed(): void
    {
        $activity = $this->activity();
        $component = $this->drawer()->call('open', $activity->id)->call('save');
        $draft = ServiceRequestRequest::whereUuid($component->get('form.uuid'))->sole();
        MedicalEventsRepository::serviceRequest()->beginSubmission($draft, ['status' => ServiceRequestStatus::ACTIVE->value]);

        $component->set('form.note', 'Змінено')
            ->call('save')
            ->assertSee(__('referrals.draft_not_editable'));

        $this->assertNotSame('Змінено', $draft->fresh()->note);
    }

    protected function drawer(): Testable
    {
        return Livewire::test(CarePlanServiceRequestRequest::class, ['carePlanId' => $this->carePlan->id]);
    }

    protected function activity(array $attributes = []): CarePlanActivity
    {
        return $this->createFhirCarePlanActivity($attributes + [
            'care_plan_id' => $this->carePlan->id,
            'author_id' => $this->employee->id,
            'kind' => 'service_request',
            'status' => CarePlanActivity::STATUS_SCHEDULED,
            'product_reference' => $this->serviceId,
            'product_reference_type' => 'service',
            'quantity' => 3,
            'quantity_system' => 'SERVICE_UNIT',
            'quantity_code' => 'PIECE',
        ]);
    }

    protected function cacheDictionary(string $key, array $items): void
    {
        Cache::forever($key, $items);
        Cache::forever($key . ':fresh', true);
    }
}
