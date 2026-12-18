<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Classes\eHealth\EHealth;
use Illuminate\Support\Facades\Validator;

trait ReadsClinicalSnapshots
{
    /**
     * Care plan as eHealth keeps it, which is signed again to cancel it. The validated response is returned unchanged,
     * since eHealth compares the signed content with the stored care plan.
     *
     * @param  string  $patientUuid
     * @param  string  $planUuid
     * @return array
     */
    protected function fetchCarePlanCancelSnapshot(string $patientUuid, string $planUuid): array
    {
        $response = EHealth::carePlan()->getDetails($patientUuid, $planUuid);
        $response->validate();
        $snapshot = $response->getData();
        Validator::make($snapshot, ['id' => ['required', 'in:'.$planUuid]])->validate();

        return $snapshot;
    }

    /**
     * Activity as eHealth keeps it, which is signed again to cancel it. The validated response is returned unchanged,
     * since eHealth compares the signed content with the stored activity.
     *
     * @param  string  $patientUuid
     * @param  string  $planUuid
     * @param  string  $activityUuid
     * @return array
     */
    protected function fetchActivityCancelSnapshot(string $patientUuid, string $planUuid, string $activityUuid): array
    {
        $response = EHealth::carePlanActivity()->getDetails($patientUuid, $planUuid, $activityUuid);
        $response->validate();
        $snapshot = $response->getData();
        Validator::make($snapshot, ['id' => ['required', 'in:'.$activityUuid]])->validate();

        return $snapshot;
    }

    protected function fetchServiceRequestSnapshot(string $patientUuid, string $requestUuid): array
    {
        $snapshot = EHealth::serviceRequest()->getById($patientUuid, $requestUuid, preserveApiKeys: true)->validate();
        if (array_is_list($snapshot) && count($snapshot) === 1) {
            $snapshot = $snapshot[0];
        }
        Validator::make($snapshot, [
            'id' => ['required', 'in:'.$requestUuid],
            'status' => ['required', 'in:active'],
            'subject.identifier.value' => ['sometimes', 'required', 'in:'.$patientUuid],
        ])->validate();

        return $snapshot;
    }
}
