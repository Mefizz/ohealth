<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityGetMany;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanGetMany;
use App\Core\Arr;
use Illuminate\Support\Str;

/**
 * Validated eHealth responses of care plans and their activities built from the synthetic resources of the tests.
 */
trait BuildsCarePlanResponses
{
    /**
     * Synthetic care plan with the keys of the eHealth API and the required fields the resource does not have.
     *
     * @param  array  $resource
     * @return array
     */
    protected function carePlanResponseData(array $resource): array
    {
        return Arr::toSnakeCase($resource) + [
            'requisition' => '0000-0000-0000-0000',
            'subject' => $this->carePlanReference('patient'),
            'managing_organization' => $this->carePlanReference('legal_entity') + ['display_value' => 'Synthetic clinic'],
            'status_history' => [],
            'inserted_at' => '2026-10-19T10:20:30Z',
            'inserted_by' => (string) Str::uuid(),
            'updated_at' => '2026-10-19T10:20:30Z',
            'updated_by' => (string) Str::uuid(),
        ];
    }

    /**
     * Validated details of the synthetic care plan.
     *
     * @param  array  $resource
     * @return CarePlanDetails
     */
    protected function carePlanDetails(array $resource): CarePlanDetails
    {
        return new CarePlanDetails($this->carePlanResponseData($resource));
    }

    /**
     * Validated list of the synthetic care plans.
     *
     * @param  list<array>  $items
     * @return CarePlanGetMany
     */
    protected function carePlanList(array $items): CarePlanGetMany
    {
        return new CarePlanGetMany($items);
    }

    /**
     * Synthetic activity with the keys of the eHealth API and the required fields the resource does not have.
     *
     * @param  array  $resource
     * @return array
     */
    protected function activityResponseData(array $resource): array
    {
        return Arr::toSnakeCase($resource) + [
            'inserted_at' => '2026-10-19T10:20:30Z',
            'inserted_by' => (string) Str::uuid(),
            'updated_at' => '2026-10-19T10:20:30Z',
            'updated_by' => (string) Str::uuid(),
        ];
    }

    /**
     * Validated details of the synthetic activity.
     *
     * @param  array  $resource
     * @return CarePlanActivityDetails
     */
    protected function activityDetails(array $resource): CarePlanActivityDetails
    {
        return new CarePlanActivityDetails($this->activityResponseData($resource));
    }

    /**
     * Validated list of the synthetic activities.
     *
     * @param  list<array>  $items
     * @return CarePlanActivityGetMany
     */
    protected function activityList(array $items): CarePlanActivityGetMany
    {
        return new CarePlanActivityGetMany($items);
    }

    /**
     * Synthetic reference to a resource of the given type.
     *
     * @param  string  $type
     * @return array
     */
    protected function carePlanReference(string $type, ?string $uuid = null): array
    {
        return ['identifier' => [
            'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $type]]],
            'value' => $uuid ?? (string) Str::uuid(),
        ]];
    }
}
