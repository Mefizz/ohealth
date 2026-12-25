<?php

declare(strict_types=1);

namespace App\Dto\ServiceRequest;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Dto\Transform\LocalDateTime;
use App\Enums\Person\ServiceRequestStatus;
use App\Livewire\ServiceRequestRequest\Forms\ServiceRequestDraftForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Service request create payload in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 * The form has no status, so the service request is created as active.
 * The performer is sent only when the patient is transferred to another legal entity,
 * its speciality also when the patient is referred to hospitalization.
 */
#[Map(source: ServiceRequestDraftForm::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: 'uuid')]
    public string $id;

    public string $status = ServiceRequestStatus::ACTIVE->value;

    public string $intent;

    public string $priority;

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'basedOn', transform: [ReferenceEhealth::class, 'resources'])]
    public array $basedOn = [];

    #[Map(source: 'category', transform: [self::class, 'category'])]
    public ?CodeableConceptEhealth $category = null;

    #[Map(source: 'serviceId', transform: [self::class, 'service'])]
    public ReferenceEhealth $code;

    #[Map(source: 'programId', transform: [self::class, 'medicalProgram'])]
    public ?ReferenceEhealth $program = null;

    #[Map(source: 'encounterUuid', transform: [ReferenceEhealth::class, 'encounter'])]
    public ReferenceEhealth $context;

    #[Map(source: 'requesterEmployeeUuid', transform: [ReferenceEhealth::class, 'employee'])]
    public ReferenceEhealth $requesterEmployee;

    #[Map(source: 'requesterLegalEntityUuid', transform: [ReferenceEhealth::class, 'legalEntity'])]
    public ReferenceEhealth $requesterLegalEntity;

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'reasonReference', transform: [ReferenceEhealth::class, 'resources'])]
    public array $reasonReference = [];

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'supportingInfo', transform: [ReferenceEhealth::class, 'resources'])]
    public array $supportingInfo = [];

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'permittedResources', transform: [ReferenceEhealth::class, 'resources'])]
    public array $permittedResources = [];

    public ?string $note = null;

    public ?string $patientInstruction = null;

    /** @var array{value: int|float, system: string, code: string} */
    #[Map(source: 'quantity', transform: [self::class, 'quantity'])]
    public array $quantity;

    /** @var array{start: string, end: string} */
    #[Map(source: 'startedAt', transform: [self::class, 'occurrencePeriod'])]
    public array $occurrencePeriod;

    /** @var array{authMethodId: string}|null */
    #[Map(source: 'informWith', transform: [self::class, 'informWith'])]
    public ?array $informWith = null;

    #[Map(source: 'performer', transform: [self::class, 'performer'])]
    public ?ReferenceEhealth $performer = null;

    #[Map(source: 'locationReference', transform: [self::class, 'location'])]
    public ?ReferenceEhealth $locationReference = null;

    #[Map(source: 'performerType', transform: [self::class, 'performerType'])]
    public ?CodeableConceptEhealth $performerType = null;

    /**
     * Category code from the form as a codeable concept of the service request categories dictionary.
     *
     * @param  string  $category
     * @return CodeableConceptEhealth|null
     */
    public static function category(string $category): ?CodeableConceptEhealth
    {
        return CodeableConceptEhealth::map(['coding' => [['system' => 'eHealth/SNOMED/service_request_categories', 'code' => $category]]]);
    }

    /**
     * Reference to the requested service or group of services.
     *
     * @param  string  $serviceId
     * @param  ServiceRequestDraftForm  $form
     * @return ReferenceEhealth
     */
    public static function service(string $serviceId, ServiceRequestDraftForm $form): ReferenceEhealth
    {
        return ReferenceEhealth::service($serviceId, $form->serviceType);
    }

    /**
     * Reference to the selected medical program, null when none is selected.
     *
     * @param  string  $programId
     * @return ReferenceEhealth|null
     */
    public static function medicalProgram(string $programId): ?ReferenceEhealth
    {
        return $programId === '' ? null : ReferenceEhealth::medicalProgram($programId);
    }

    /**
     * Number of services from the form in the units it is counted in; a whole number is sent as an integer.
     *
     * @param  int|float|string  $quantity
     * @param  ServiceRequestDraftForm  $form
     * @return array{value: int|float, system: string, code: string}
     */
    public static function quantity(int|float|string $quantity, ServiceRequestDraftForm $form): array
    {
        $value = (float) $quantity;

        return [
            'value' => fmod($value, 1.0) === 0.0 ? (int) $value : $value,
            'system' => $form->quantitySystem,
            'code' => $form->quantityCode,
        ];
    }

    /**
     * Period from the form as ISO 8601 date-times in UTC.
     *
     * @param  string  $startedAt
     * @param  ServiceRequestDraftForm  $form
     * @return array{start: string, end: string}
     */
    public static function occurrencePeriod(string $startedAt, ServiceRequestDraftForm $form): array
    {
        return [
            'start' => LocalDateTime::toUtc($startedAt, $form->startTime),
            'end' => LocalDateTime::toUtc($form->endedAt, $form->endTime),
        ];
    }

    /**
     * Authentication method the patient is informed with, null when the patient is not informed.
     *
     * @param  string  $authMethodId
     * @return array{authMethodId: string}|null
     */
    public static function informWith(string $authMethodId): ?array
    {
        return $authMethodId === '' ? null : ['authMethodId' => $authMethodId];
    }

    /**
     * Reference to the legal entity the patient is transferred to, null for the other categories.
     *
     * @param  string  $performer
     * @param  ServiceRequestDraftForm  $form
     * @return ReferenceEhealth|null
     */
    public static function performer(string $performer, ServiceRequestDraftForm $form): ?ReferenceEhealth
    {
        return $form->isTransferOfCare() ? ReferenceEhealth::legalEntity($performer) : null;
    }

    /**
     * Reference to the division the patient is transferred to, null for the other categories.
     *
     * @param  string  $location
     * @param  ServiceRequestDraftForm  $form
     * @return ReferenceEhealth|null
     */
    public static function location(string $location, ServiceRequestDraftForm $form): ?ReferenceEhealth
    {
        return $form->isTransferOfCare() ? ReferenceEhealth::division($location) : null;
    }

    /**
     * Speciality of the performer as a codeable concept, null unless the patient is transferred to another legal entity
     * or referred to hospitalization, or when no speciality is selected.
     *
     * @param  string  $performerType
     * @param  ServiceRequestDraftForm  $form
     * @return CodeableConceptEhealth|null
     */
    public static function performerType(string $performerType, ServiceRequestDraftForm $form): ?CodeableConceptEhealth
    {
        return ($form->isTransferOfCare() || $form->isHospitalization()) && $performerType !== ''
            ? CodeableConceptEhealth::map(['coding' => [['system' => 'SPECIALITY_TYPE', 'code' => $performerType]]])
            : null;
    }
}
