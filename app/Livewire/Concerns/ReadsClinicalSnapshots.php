<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Classes\eHealth\EHealth;
use Illuminate\Support\Facades\Validator;

trait ReadsClinicalSnapshots
{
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
}
