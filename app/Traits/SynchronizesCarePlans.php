<?php

declare(strict_types=1);

namespace App\Traits;

use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanGetMany;
use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Core\Arr;
use App\Repositories\Repository;
use Illuminate\Validation\ValidationException;
use Throwable;

trait SynchronizesCarePlans
{
    /**
     * Fetch the details and the activities of the given care plans and store them.
     *
     * @param  CarePlanGetMany|list<array{id: string}>  $carePlans
     * @param  int|null  $personId
     * @param  int  $legalEntityId
     * @param  string|null  $patientUuid
     * @param  string|null  $token
     * @return void
     * @throws Throwable
     */
    protected function synchronizeResources(CarePlanGetMany|array $carePlans, ?int $personId, int $legalEntityId, ?string $patientUuid = null, ?string $token = null): void
    {
        $repository = Repository::carePlan();
        $planApi = EHealth::carePlan();
        foreach ($carePlans as $summary) {
            $patient = $repository->resolvePatientContext($personId, $patientUuid ?? data_get($summary, 'subject.identifier.value'));
            if ($token !== null) {
                $planApi->withToken($token);
            }
            /** @var CarePlanDetails $details */
            $details = $planApi->getDetails($patient['uuid'], $summary['id'])->validate();
            if ($details->get('id') !== $summary['id']) {
                throw ValidationException::withMessages(['id' => 'Care Plan details do not match the requested resource.']);
            }
            $activities = $this->fetchAllActivityResources($patient['uuid'], $summary['id'], token: $token);
            $repository->syncWithActivities($details, $activities, $patient['id'], $legalEntityId);
        }
    }

    protected function synchronizePatient(string $patientUuid, int $personId, int $legalEntityId, array $query = []): void
    {
        $summaries = $this->collectSummaries(fn (int $page) => EHealth::carePlan()->getBySearchParams($patientUuid, array_replace($query, ['page' => $page])));
        $this->synchronizeResources($summaries, $personId, $legalEntityId, $patientUuid);
    }

    protected function synchronizeSearch(array $query, int $legalEntityId): void
    {
        $summaries = $this->collectSummaries(fn (int $page) => EHealth::carePlan()->getMany(array_replace($query, ['page' => $page])));
        $this->synchronizeResources($summaries, null, $legalEntityId);
    }

    /**
     * Collect the care plans of every page of a list.
     *
     * @param  callable(int): EHealthResponse  $fetch  Request of the given page
     * @return CarePlanGetMany
     * @throws ValidationException When eHealth repeats a care plan on another page
     */
    protected function collectSummaries(callable $fetch): CarePlanGetMany
    {
        $summaries = [];
        $seen = [];
        for ($page = 1; ; $page++) {
            $response = $fetch($page);
            /** @var CarePlanGetMany $items */
            $items = $response->validate();
            foreach ($items as $item) {
                if (isset($seen[$item['id']])) {
                    throw ValidationException::withMessages(['paging' => 'Care Plan pagination repeated a resource.']);
                }
                $seen[$item['id']] = true;
                $summaries[] = $item;
            }
            $lastPage = $response->getPaging()['total_pages'] ?? null;
            if ($items->isEmpty() || ($lastPage !== null && $page >= (int) $lastPage)) {
                break;
            }
        }

        return new CarePlanGetMany($summaries);
    }

    protected function fetchAllActivityResources(string $patientUuid, string $planUuid, array $query = [], ?string $token = null): array
    {
        $api = EHealth::carePlanActivity();
        if ($token !== null) {
            $api->withToken($token);
        }
        $resources = [];
        for ($page = 1; ; $page++) {
            $response = $api->getSummary($patientUuid, $planUuid, array_replace($query, ['page' => $page]));
            $items = $response->validate();
            foreach ($items as $item) {
                $id = Arr::toCamelCase($item)['id'];
                if (isset($resources[$id])) {
                    throw ValidationException::withMessages(['paging' => 'Activity pagination repeated a resource.']);
                }
                $resource = $api->getDetails($patientUuid, $planUuid, $id)->validate();
                if ($resource['id'] !== $id) {
                    throw ValidationException::withMessages(['id' => 'Activity details do not match the requested resource.']);
                }
                $resources[$id] = $resource;
            }
            $lastPage = $response->getPaging()['total_pages'] ?? null;
            if ($items === [] || ($lastPage !== null && $page >= (int) $lastPage)) {
                break;
            }
        }

        return array_values($resources);
    }
}
