<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Dto\CodeableConcept\Model as CodeableConceptModel;
use App\Dto\Reference\Model as ReferenceModel;
use App\Models\EhealthJob;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Change of a service request eHealth processed, mapped to database attributes. Null leaves the stored value as it is.
 * Read from the request stored with the job, since the job is finished in the queue, where the form is gone.
 */
#[Map(source: EhealthJob::class)]
class ModelProcessed
{
    #[Map(source: '[request_data][changes?][status]')]
    public ?string $status = null;

    /**
     * Status kept only locally, such as the one of a service request taken into work.
     */
    #[Map(source: '[request_data][operationContext?][localStatus]')]
    public ?string $localStatus = null;

    #[Map(source: '[request_data][changes?][programProcessingStatus]')]
    public ?string $programProcessingStatus = null;

    #[Map(source: '[request_data][changes?][statusReason]', transform: [CodeableConceptModel::class, 'map'])]
    public ?CodeableConceptModel $statusReason = null;

    #[Map(source: '[request_data][changes?][explanatoryLetter]')]
    public ?string $explanatoryLetter = null;

    #[Map(source: '[request_data][changes?][program]', transform: [ReferenceModel::class, 'map'])]
    public ?ReferenceModel $program = null;
}
