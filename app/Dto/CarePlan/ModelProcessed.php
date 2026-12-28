<?php

declare(strict_types=1);

namespace App\Dto\CarePlan;

use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Models\EhealthJob;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Change of a care plan eHealth processed, mapped to database attributes. Null leaves the stored value as it is.
 * Read from the request stored with the job, since the job is finished in the queue, where the form is gone.
 */
#[Map(source: EhealthJob::class)]
class ModelProcessed
{
    #[Map(source: '[request_data][changes?][status]')]
    public ?string $status = null;

    #[Map(source: '[request_data][changes?][statusReason]', transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $statusReason = null;
}
