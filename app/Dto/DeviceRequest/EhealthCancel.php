<?php

declare(strict_types=1);

namespace App\Dto\DeviceRequest;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Enums\Person\DeviceRequestStatus;
use App\Livewire\DeviceRequest\Forms\DeviceRequestCancellationForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Fields a device request is signed with to be revoked or marked as entered in error, in the format expected by
 * the eHealth API: the new status and the reason with the explanation of the user as its text.
 */
#[Map(source: DeviceRequestCancellationForm::class)]
class EhealthCancel
{
    use EhealthMapping;

    #[Map(transform: [self::class, 'status'])]
    public string $status;

    #[Map(transform: [self::class, 'statusReason'])]
    public CodeableConceptEhealth $statusReason;

    /**
     * Status in the spelling of the signed content, which differs from the one eHealth returns.
     *
     * @param  DeviceRequestStatus  $status
     * @return string
     */
    public static function status(DeviceRequestStatus $status): string
    {
        return str_replace('-', '_', $status->value);
    }

    /**
     * Reason code from the form as a codeable concept of the dictionary of the selected action.
     *
     * @param  string  $statusReason
     * @param  DeviceRequestCancellationForm  $form
     * @return CodeableConceptEhealth|null
     */
    public static function statusReason(string $statusReason, DeviceRequestCancellationForm $form): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::map([
            'coding' => [['system' => $form->reasonDictionary(), 'code' => $statusReason]],
            'text' => trim($form->explanation) ?: null,
        ]);
    }
}
