<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\Employee\Employee;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Encounter;
use App\Repositories\Repository;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Stored care plans and activities built from flat attributes or from the synthetic resources of the tests.
 */
trait CreatesFhirCarePlans
{
    use BuildsCarePlanResponses;

    protected function assertFhirCarePlanStored(array $expected): void
    {
        $query = CarePlan::query();
        foreach (['id', 'uuid', 'title', 'person_id'] as $key) {
            if (array_key_exists($key, $expected)) {
                $query->where($key, $expected[$key]);
            }
        }
        $plan = $query->firstOrFail();
        $resource = Repository::carePlan()->getResource($plan->id);
        foreach ($expected as $key => $value) {
            $actual = match ($key) {
                'terms_of_service' => data_get($resource, 'termsOfService.coding.0.code'),
                'inform_with' => data_get($resource, 'informWith.authMethodId'),
                'context' => $resource['context'] ?? null,
                default => $plan->getAttribute($key),
            };
            $this->assertEquals($value, $actual, $key);
        }
    }

    protected function assertFhirActivityStored(array $expected): void
    {
        $query = CarePlanActivity::query();
        foreach (['id', 'uuid', 'care_plan_id'] as $key) {
            if (array_key_exists($key, $expected)) {
                $query->where($key, $expected[$key]);
            }
        }
        $activity = $query->firstOrFail();
        $resource = Repository::carePlanActivity()->getResource($activity->id);
        foreach ($expected as $key => $value) {
            $actual = match ($key) {
                'quantity' => data_get($resource, 'detail.quantity.value'),
                'product_reference' => data_get($resource, 'detail.productReference.identifier.value'),
                'program' => data_get($resource, 'detail.program.identifier.value'),
                default => $activity->getAttribute($key),
            };
            $this->assertEquals($value, $actual, $key);
        }
    }

    /**
     * Store the synthetic care plan the way the eHealth details are stored.
     *
     * @param  array  $resource
     * @param  int  $personId
     * @param  int  $legalEntityId
     * @return CarePlan
     */
    protected function storeCarePlan(array $resource, int $personId, int $legalEntityId): CarePlan
    {
        return Repository::carePlan()->sync($this->carePlanDetails($resource), $personId, $legalEntityId);
    }

    /**
     * Store the synthetic activity the way the eHealth details are stored.
     *
     * @param  array  $resource
     * @param  CarePlan  $carePlan
     * @return CarePlanActivity
     */
    protected function storeCarePlanActivity(array $resource, CarePlan $carePlan): CarePlanActivity
    {
        return Repository::carePlanActivity()->sync($this->activityDetails($resource), $carePlan);
    }

    /**
     * Store a care plan with the given attributes, the other ones have synthetic values.
     *
     * @param  array  $attributes
     * @return CarePlan
     */
    protected function createFhirCarePlan(array $attributes): CarePlan
    {
        $attributes += [
            'uuid' => (string) Str::uuid(),
            'status' => 'draft',
            'category' => 'TEST',
            'title' => 'Synthetic fixture',
            'terms_of_service' => 'OUTPATIENT',
            'period_start' => now()->toDateString(),
        ];
        $encounterId = $attributes['encounter_id'] ?? null;

        $carePlan = $this->storeCarePlan([
            'id' => $attributes['uuid'],
            'status' => $attributes['status'],
            'title' => $attributes['title'],
            'intent' => 'order',
            'category' => $this->fixtureConcept('eHealth/care_plan_categories', $attributes['category']),
            'termsOfService' => $this->fixtureConcept('PROVIDING_CONDITION', $attributes['terms_of_service']),
            'period' => [
                'start' => $this->fixtureInstant($attributes['period_start']),
                'end' => isset($attributes['period_end']) ? $this->fixtureInstant($attributes['period_end'], '23:59:59') : null,
            ],
            'addresses' => $attributes['addresses'] ?? [],
            'author' => $this->carePlanReference('employee', Employee::find($attributes['author_id'] ?? null)?->uuid),
            'encounter' => $this->carePlanReference('encounter', Encounter::find($encounterId)?->uuid),
            'managingOrganization' => $this->carePlanReference('legal_entity', LegalEntity::findOrFail($attributes['legal_entity_id'])->uuid),
            'supportingInfo' => array_map(
                fn(array $episode): array => $this->carePlanReference('episode_of_care', $episode['uuid']),
                $attributes['supporting_info']['episodes'] ?? [],
            ),
        ], (int) $attributes['person_id'], (int) $attributes['legal_entity_id']);

        $carePlan->update(['author_id' => $attributes['author_id'] ?? null]);

        return $carePlan;
    }

    /**
     * Codeable concept with the only coding.
     *
     * @param  string  $system
     * @param  string  $code
     * @return array
     */
    protected function fixtureConcept(string $system, string $code): array
    {
        return ['coding' => [['system' => $system, 'code' => $code]]];
    }

    /**
     * Moment in UTC of a date or a date-time in the application timezone.
     *
     * @param  CarbonInterface|string  $date
     * @param  string  $time  Time of a value given without one
     * @return string
     */
    protected function fixtureInstant(CarbonInterface|string $date, string $time = '00:00:00'): string
    {
        $moment = $date instanceof CarbonInterface ? $date->toImmutable() : CarbonImmutable::parse($date, config('app.timezone'));

        return (is_string($date) && strlen($date) === 10 ? $moment->setTimeFromTimeString($time) : $moment)
            ->utc()
            ->toIso8601ZuluString();
    }

    protected function grantCarePlanWriteApproval(CarePlan $plan, Employee $employee): void
    {
        $identifier = \App\Models\MedicalEvents\Sql\Identifier::create(['value' => $employee->uuid]);
        $plan->approvals()->create([
            'uuid' => (string) Str::uuid(),
            'granted_to_id' => $identifier->id,
            'granted_to_type' => 'employee',
            'access_level' => 'write',
            'status' => 'active',
            'is_verified' => true,
            'expires_at' => now()->addYear(),
        ]);
        $plan->unsetRelation('approvals');
    }

    /**
     * Store an activity with the given attributes, the other ones have synthetic values.
     *
     * @param  array  $attributes
     * @return CarePlanActivity
     */
    protected function createFhirCarePlanActivity(array $attributes): CarePlanActivity
    {
        $attributes += ['uuid' => (string) Str::uuid(), 'status' => 'draft', 'kind' => 'service_request'];
        $carePlan = CarePlan::findOrFail($attributes['care_plan_id']);
        $productTypes = ['medication_request' => 'medication', 'device_request' => 'device_definition', 'service_request' => 'service'];

        $detail = [
            'kind' => $attributes['kind'],
            'status' => $attributes['status'],
            'doNotPerform' => false,
            'description' => $attributes['description'] ?? null,
            'remainingQuantityType' => $attributes['remaining_quantity_type'] ?? null,
            'reasonReference' => array_map(function (string $reference): array {
                [$type, $uuid] = explode('/', $reference, 2);

                return $this->carePlanReference(Str::snake($type), $uuid);
            }, $attributes['reason_reference'] ?? []),
            'goal' => array_map(
                fn(string $code): array => $this->fixtureConcept('eHealth/care_plan_activity_goals', $code),
                $attributes['goal'] ?? [],
            ),
        ];

        foreach (['quantity', 'daily_amount', 'remaining_quantity'] as $field) {
            if (isset($attributes[$field])) {
                $detail[Str::camel($field)] = [
                    'value' => $attributes[$field],
                    'system' => $attributes[$field . '_system'] ?? null,
                    'code' => $attributes[$field . '_code'] ?? null,
                ];
            }
        }

        if (isset($attributes['product_reference'])) {
            $detail['productReference'] = $this->carePlanReference(
                $attributes['product_reference_type'] ?? $productTypes[$attributes['kind']],
                $attributes['product_reference'],
            );
        }

        if (isset($attributes['program'])) {
            $detail['program'] = $this->carePlanReference('medical_program', $attributes['program']);
        }

        if (isset($attributes['reason_code'])) {
            $detail['reasonCode'] = [$this->fixtureConcept('eHealth/ICD10_AM/condition_codes', $attributes['reason_code'])];
        }

        if (isset($attributes['status_reason'])) {
            $detail['statusReason'] = $this->fixtureConcept('synthetic/activity-status-reasons', $attributes['status_reason']);
        }

        if (isset($attributes['scheduled_period_start'])) {
            $detail['scheduledPeriod'] = [
                'start' => $this->fixtureInstant($attributes['scheduled_period_start']),
                'end' => isset($attributes['scheduled_period_end'])
                    ? $this->fixtureInstant($attributes['scheduled_period_end'], '23:59:59')
                    : null,
            ];
        }

        $activity = $this->storeCarePlanActivity([
            'id' => $attributes['uuid'],
            'carePlan' => $this->carePlanReference('care_plan', $carePlan->uuid),
            'author' => [$this->carePlanReference('employee', Employee::find($attributes['author_id'] ?? null)?->uuid)],
            'detail' => $detail,
        ], $carePlan);

        return Repository::carePlanActivity()->presentForUi($activity);
    }
}
