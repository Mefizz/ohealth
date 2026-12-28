<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Livewire\ServiceRequest\Forms\ServiceRequestCancellationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Fields a service request is signed with to be cancelled or recalled, in the format expected by the eHealth API:
 * the reason and the explanation behind it.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: ServiceRequestCancellationForm::class)]
class EhealthCancel
{
    use EhealthMapping;

    #[Map(transform: [self::class, 'statusReason'])]
    public CodeableConceptEhealth $statusReason;

    public string $explanatoryLetter;

    /**
     * Reason code from the form as a codeable concept of the dictionary of the selected action.
     *
     * @param  string  $statusReason
     * @param  ServiceRequestCancellationForm  $form
     * @return CodeableConceptEhealth|null
     */
    public static function statusReason(string $statusReason, ServiceRequestCancellationForm $form): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::fromDictionaryCode($form->reasonDictionary(), $statusReason);
    }
}
