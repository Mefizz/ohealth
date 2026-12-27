<?php

declare(strict_types=1);

namespace App\Dto\DeviceRequest;

use App\Dto\ServiceRequest\DraftForm as ServiceRequestDraftFormData;
use App\Enums\DeviceRequest\CodeType;
use App\Enums\ResourceType;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\IsNotNull;

/**
 * Device request draft from the database mapped to form values.
 * Read by index, since a property path would call the relation methods of the model.
 * Properties are named after the form fields, so the form is filled with the DTO itself.
 * The form fields are not nullable, so a value the draft does not have keeps the default of the property.
 */
#[Map(source: DeviceRequestRequest::class)]
class DraftForm
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[person][uuid]')]
    public string $patientUuid;

    #[Map(source: '[requestPayload][data][encounter_uuid]')]
    public string $encounterUuid;

    #[Map(source: '[employee][uuid]', if: new IsNotNull())]
    public string $requesterEmployeeUuid = '';

    #[Map(source: '[employee][legalEntity][uuid]', if: new IsNotNull())]
    public string $requesterLegalEntityUuid = '';

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[requestPayload]', transform: [self::class, 'basedOn'])]
    public array $basedOn = [];

    #[Map(source: '[requestPayload][data][device_code_type?]', if: new IsNotNull())]
    public string $codeType = CodeType::CLASSIFICATION_TYPE->value;

    #[Map(source: '[requestPayload][data][device_code_system?]', if: new IsNotNull())]
    public string $deviceSystem = '';

    #[Map(source: '[deviceId]')]
    public string $deviceId;

    #[Map(source: '[requestPayload][data][device_name?]', if: new IsNotNull())]
    public string $deviceName = '';

    #[Map(source: '[programId]', if: new IsNotNull())]
    public string $programId = '';

    #[Map(source: '[requestPayload][data][quantity?]')]
    public ?int $quantity = null;

    #[Map(source: '[requestPayload][data][quantity_code?]', if: new IsNotNull())]
    public string $quantityCode = '';

    #[Map(source: '[startedAt]', transform: [ServiceRequestDraftFormData::class, 'date'])]
    public string $startedAt = '';

    #[Map(source: '[startedAt]', transform: [ServiceRequestDraftFormData::class, 'time'])]
    public string $startTime = '';

    #[Map(source: '[endedAt]', transform: [ServiceRequestDraftFormData::class, 'date'])]
    public string $endedAt = '';

    #[Map(source: '[endedAt]', transform: [ServiceRequestDraftFormData::class, 'time'])]
    public string $endTime = '';

    #[Map(source: '[note]', if: new IsNotNull())]
    public string $note = '';

    #[Map(source: '[requestPayload][data][inform_with?]', if: new IsNotNull())]
    public string $informWith = '';

    #[Map(source: '[requestPayload][data][auth_type?]', if: new IsNotNull())]
    public string $authType = '';

    #[Map(source: '[requestPayload][data][confirmed_phone?]', if: new IsNotNull())]
    public string $confirmedPhone = '';

    /** @var list<array{uuid: string, type: string}> */
    #[Map(source: '[requestPayload][data][reason_reference?]', if: new IsNotNull())]
    public array $reasonReference = [];

    /** @var array<string, mixed> */
    #[Map(source: '[requestPayload][data][parameter_values?]', if: new IsNotNull())]
    public array $parameterValues = [];

    /** @var list<array<string, mixed>> */
    #[Map(source: '[requestPayload][data][parameter?]', if: new IsNotNull())]
    public array $parameter = [];

    /**
     * References to the care plan and its activity, empty for a device request issued separately.
     *
     * @param  array{carePlanUuid?: string|null, activityUuid?: string|null}  $payload
     * @return list<array{uuid: string, type: string}>
     */
    public static function basedOn(array $payload): array
    {
        return isset($payload['carePlanUuid'], $payload['activityUuid'])
            ? [
                ['uuid' => $payload['carePlanUuid'], 'type' => ResourceType::CARE_PLAN->value],
                ['uuid' => $payload['activityUuid'], 'type' => ResourceType::ACTIVITY->value],
            ]
            : [];
    }
}
