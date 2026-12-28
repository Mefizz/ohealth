<?php

declare(strict_types=1);

namespace App\Dto\DeviceRequest;

use App\Dto\CodeableConcept\Ehealth as CodeableConceptEhealth;
use App\Dto\EhealthMapping;
use App\Dto\Reference\Ehealth as ReferenceEhealth;
use App\Dto\Transform\LocalDateTime;
use App\Enums\DeviceRequest\CodeType;
use App\Enums\Person\DeviceRequestStatus;
use App\Livewire\DeviceRequestRequest\Forms\DeviceRequestDraftForm;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Device request create payload in the format expected by the eHealth API.
 * Properties without #[Map] are taken from the form property with the same name.
 * The form has no status, so the device request is created as active.
 * The device is sent either by its type or by its model.
 */
#[Map(source: DeviceRequestDraftForm::class)]
class Ehealth
{
    use EhealthMapping;

    #[Map(source: 'uuid')]
    public string $id;

    public string $status = DeviceRequestStatus::ACTIVE->value;

    public string $intent;

    public string $priority;

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'basedOn', transform: [ReferenceEhealth::class, 'resources'])]
    public array $basedOn = [];

    #[Map(source: 'deviceId', transform: [self::class, 'type'])]
    public ?CodeableConceptEhealth $code = null;

    #[Map(source: 'deviceId', transform: [self::class, 'model'])]
    public ?ReferenceEhealth $codeReference = null;

    #[Map(source: 'programId', transform: [self::class, 'medicalProgram'])]
    public ?ReferenceEhealth $program = null;

    #[Map(source: 'encounterUuid', transform: [ReferenceEhealth::class, 'encounter'])]
    public ReferenceEhealth $encounter;

    #[Map(source: 'requesterEmployeeUuid', transform: [ReferenceEhealth::class, 'employee'])]
    public ReferenceEhealth $requester;

    /**
     * Moment the device request is signed at.
     */
    #[Map(source: 'uuid', transform: [self::class, 'now'])]
    public string $authoredOn;

    /** @var array{start: string, end: string} */
    #[Map(source: 'startedAt', transform: [self::class, 'occurrencePeriod'])]
    public array $occurrencePeriod;

    /** @var array{value: int, system: string, code: string}|null */
    #[Map(source: 'quantity', transform: [self::class, 'quantity'])]
    public ?array $quantity = null;

    /** @var list<ReferenceEhealth> */
    #[Map(source: 'reasonReference', transform: [ReferenceEhealth::class, 'resources'])]
    public array $reason = [];

    /**
     * Parameters of the device, each with its code and one of the values.
     *
     * @var list<array<string, mixed>>|null
     */
    #[Map(source: 'parameter', transform: [self::class, 'parameter'])]
    public ?array $parameter = null;

    public ?string $note = null;

    /**
     * UUID of the authentication method the patient is informed with.
     */
    public ?string $informWith = null;

    /**
     * Type of the requested device, null when it is requested by its model.
     *
     * @param  string  $deviceId
     * @param  DeviceRequestDraftForm  $form
     * @return CodeableConceptEhealth|null
     */
    public static function type(string $deviceId, DeviceRequestDraftForm $form): ?CodeableConceptEhealth
    {
        return $form->codeType === CodeType::CLASSIFICATION_TYPE->value
            ? CodeableConceptEhealth::map(['coding' => [['system' => $form->deviceSystem, 'code' => $deviceId]]])
            : null;
    }

    /**
     * Reference to the model of the requested device, null when it is requested by its type.
     *
     * @param  string  $deviceId
     * @param  DeviceRequestDraftForm  $form
     * @return ReferenceEhealth|null
     */
    public static function model(string $deviceId, DeviceRequestDraftForm $form): ?ReferenceEhealth
    {
        return $form->codeType === CodeType::DEVICE_DEFINITION->value ? ReferenceEhealth::deviceDefinition($deviceId) : null;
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
     * Current moment as an ISO 8601 date-time in UTC.
     *
     * @return string
     */
    public static function now(): string
    {
        return CarbonImmutable::now()->utc()->toIso8601ZuluString();
    }

    /**
     * Period from the form as ISO 8601 date-times in UTC.
     *
     * @param  string  $startedAt
     * @param  DeviceRequestDraftForm  $form
     * @return array{start: string, end: string}
     */
    public static function occurrencePeriod(string $startedAt, DeviceRequestDraftForm $form): array
    {
        return [
            'start' => LocalDateTime::toUtc($startedAt, $form->startTime),
            'end' => LocalDateTime::toUtc($form->endedAt, $form->endTime),
        ];
    }

    /**
     * Number of devices from the form in the units it is counted in, null when it is not limited.
     *
     * @param  int|float|string|null  $quantity
     * @param  DeviceRequestDraftForm  $form
     * @return array{value: int, system: string, code: string}|null
     */
    public static function quantity(int|float|string|null $quantity, DeviceRequestDraftForm $form): ?array
    {
        return blank($quantity)
            ? null
            : ['value' => (int) $quantity, 'system' => $form->quantitySystem, 'code' => $form->quantityCode];
    }

    /**
     * Parameters of the device, null when none are filled in.
     *
     * @param  list<array<string, mixed>>  $parameter
     * @return list<array<string, mixed>>|null
     */
    public static function parameter(array $parameter): ?array
    {
        return $parameter === [] ? null : $parameter;
    }

    /**
     * A parameter can have the value zero.
     *
     * @return list<string>
     */
    protected function keepWhenSet(): array
    {
        return ['parameter'];
    }
}
