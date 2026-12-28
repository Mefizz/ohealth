<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestRequestForm;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

/**
 * Fields of a local draft changed on its edit page, mapped from the form to the model attributes.
 * The priority is stored as a related record, so it is not mapped to the model.
 */
#[Map(source: ServiceRequestRequestForm::class, target: ServiceRequestRequest::class)]
class ModelUpdate
{
    #[Map(target: 'note')]
    public ?string $note = null;

    #[Map(target: 'patientInstruction')]
    public ?string $patientInstruction = null;

    #[Map(if: new SourceClass(ServiceRequestRequestForm::class))]
    public string $priority = 'routine';
}
