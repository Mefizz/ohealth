<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use App\Repositories\MedicalEvents\Repository;
use App\Services\MedicalEvents\Mappers\ServiceRequestMapper;

/**
 * Service requests stored the way the ones received from eHealth are.
 */
trait StoresServiceRequests
{
    /**
     * Store a service request described by plain fields. One based on an activity takes the program of the activity.
     *
     * @param  array<string, mixed>  $data
     * @param  int  $personId
     * @param  array<string, string|null>  $uuids  UUIDs of the patient, encounter, employee and legal entity
     * @return ServiceRequestRequest
     */
    protected function storeServiceRequest(array $data, int $personId, array $uuids): ServiceRequestRequest
    {
        $activity = CarePlanActivity::whereUuid($data['based_on_uuid'] ?? null)->first();
        $data += [
            'context_type' => 'encounter',
            'program_id' => $activity?->programUuid(),
            'care_plan_uuid' => $activity?->carePlan->uuid,
        ];
        $resource = (new ServiceRequestMapper())->toFhir($data, [
            'resource' => [],
            'timezone' => config('app.timezone'),
            'carePlanUuid' => $data['care_plan_uuid'],
            ...$uuids,
        ]);

        return Repository::serviceRequest()->storeResource($resource, $personId, $data['employee_id'] ?? null);
    }
}
