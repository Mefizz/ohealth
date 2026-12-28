<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Enums\ResourceType;
use App\Livewire\ServiceRequest\Forms\ServiceRequestCompletionForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Service request completion payload in the format expected by the eHealth API: the medical record of the provided
 * service.
 */
#[Map(source: ServiceRequestCompletionForm::class)]
class EhealthComplete
{
    use EhealthMapping;

    #[Map(source: 'resourceUuid', transform: [self::class, 'completedWith'])]
    public ReferenceEhealth $completedWith;

    /**
     * Reference to the medical record selected in the form.
     *
     * @param  string  $resourceUuid
     * @param  ServiceRequestCompletionForm  $form
     * @return ReferenceEhealth
     */
    public static function completedWith(string $resourceUuid, ServiceRequestCompletionForm $form): ReferenceEhealth
    {
        return match (ResourceType::from($form->resourceType)) {
            ResourceType::PROCEDURE => ReferenceEhealth::procedure($resourceUuid),
            ResourceType::DIAGNOSTIC_REPORT => ReferenceEhealth::diagnosticReport($resourceUuid),
            default => ReferenceEhealth::encounter($resourceUuid),
        };
    }
}
