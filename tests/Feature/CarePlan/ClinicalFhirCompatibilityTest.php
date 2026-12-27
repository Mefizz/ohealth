<?php

declare(strict_types=1);

namespace Tests\Feature\CarePlan;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Dto\MedicationRequestRequest\Model as MedicationRequestData;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use App\Repositories\CarePlanRepository;
use App\Repositories\CarePlanActivityRepository;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsMedicationRequestResponses;
use Tests\Concerns\StoresServiceRequests;
use Tests\TestCase;

class ClinicalFhirCompatibilityTest extends TestCase
{
    use BuildsMedicationRequestResponses;
    use DatabaseTransactions;
    use StoresServiceRequests;

    public function test_plan_activities_prescriptions_and_referrals_preserve_shared_primitives(): void
    {
        Http::preventStrayRequests();
        $native = $this->medicationRequestResource();
        $person = Person::create(['uuid' => $native['person']['id'], 'birth_date' => '1990-01-01', 'gender' => 'MALE']);
        $typeId = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->value('id')
            ?? DB::table('legal_entity_types')->insertGetId(['name' => 'PRIMARY_CARE']);
        $legalEntity = LegalEntity::create(['uuid' => (string) Str::uuid(), 'status' => 'ACTIVE', 'sync_status' => 'COMPLETED',
            'legal_entity_type_id' => $typeId, 'is_active' => true]);
        $planResource = $this->fixture('CarePlan/plan.json');
        $planResource['id'] = $native['based_on'][0]['identifier']['value'];
        $planResource['period']['end'] = '2026-11-01T21:59:59.123456Z';
        $plan = app(CarePlanRepository::class)->storeResource($planResource, $person->id, $legalEntity->id);
        $activityResource = $this->fixture('CarePlan/activity.json');
        $activityResource['id'] = $native['based_on'][1]['identifier']['value'];
        $activityResource['carePlan']['identifier']['value'] = $plan->uuid;
        $activityResource['detail']['productReference']['identifier']['value'] = $native['medication_info']['medication_id'];
        $activity = app(CarePlanActivityRepository::class)->storeResource($activityResource, $plan);
        $prescription = objectMapper()->map(new MedicationRequestDetails($native), MedicationRequestData::class);
        Repository::medicationRequest()->syncMany([$prescription], $person, MedicationRequestRequest::TYPE_REQUEST);
        $relations = ['references.type.coding', 'dosageInstructions', 'period', 'category.coding'];
        $request = MedicationRequestRequest::with($relations)->whereUuid($native['id'])->sole();

        $referralResource = $this->fixture('ServiceRequest/resource.json');
        $serviceActivity = $activityResource;
        $serviceActivity['id'] = (string) Str::uuid();
        $serviceActivity['detail']['kind'] = 'service_request';
        $serviceActivity['detail']['productReference'] = $referralResource['code'];
        app(CarePlanActivityRepository::class)->storeResource($serviceActivity, $plan);
        $referralResource['basedOn'] = [$activityResource['carePlan'], [
            'identifier' => ['value' => $serviceActivity['id'], 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => 'activity']]]],
        ]];
        $referral = $this->storeServiceRequestResource($referralResource, $person->id);

        // Reimporting any owner must not mutate another module's references or periods.
        Repository::medicationRequest()->syncMany([$prescription], $person, MedicationRequestRequest::TYPE_REQUEST);
        $this->storeServiceRequestResource($referralResource, $person->id);
        app(CarePlanRepository::class)->storeResource($planResource, $person->id, $legalEntity->id);
        $this->assertSame(
            $this->clinicalValues($request),
            $this->clinicalValues(MedicationRequestRequest::with($relations)->findOrFail($request->id)),
        );
        $this->assertEquals($referralResource, $this->serviceRequestResource($referral->fresh()));
        $this->assertEquals($activityResource, app(CarePlanActivityRepository::class)->getResource($activity->id));
        $this->assertSame($planResource['period'], app(CarePlanRepository::class)->getResource($plan->id)['period']);
    }

    /**
     * Stored values without the time of their storage.
     */
    private function clinicalValues(MedicationRequestRequest $request): array
    {
        return array_filter(
            Arr::dot($request->toArray()),
            static fn(string $key): bool => !Str::endsWith($key, ['createdAt', 'updatedAt', 'created_at', 'updated_at', 'detailsSyncedAt', 'details_synced_at']),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function fixture(string $path): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/'.$path)), true, flags: JSON_THROW_ON_ERROR);
    }
}
