<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Jobs\CarePlanFullSync;
use App\Models\CarePlan;
use ReflectionMethod;

trait SyncsCarePlanApprovals
{
    /**
     * Run the part of the synchronization job that reads and stores the approvals of the care plan.
     *
     * @param  CarePlan  $carePlan
     * @return void
     */
    protected function syncCarePlanApprovals(CarePlan $carePlan): void
    {
        new ReflectionMethod(CarePlanFullSync::class, 'syncApprovals')->invoke(new CarePlanFullSync(), $carePlan->fresh('person'));
    }
}
