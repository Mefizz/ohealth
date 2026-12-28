<?php

declare(strict_types=1);

namespace App\Dto\DeviceRequest;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Dto\Reference\Model as ReferenceModel;
use App\Dto\Transform\LocalDateTime;
use App\Enums\Person\DeviceRequestStatus;
use App\Enums\ResourceType;
use App\Livewire\DeviceRequestRequest\Forms\DeviceRequestDraftForm;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Draft form or validated eHealth response of a device request mapped to model attributes, which are then mapped to the model.
 * DeviceRequestDetails is used for mapping eHealth response data, DeviceRequestDraftForm is used for mapping a draft.
 * Properties without a mapping for the source keep their defaults, so a draft keeps the draft status.
 * Every property stored on the device request has a #[Map] for the model, since Eloquent attributes are not declared
 * properties and the mapper copies a property without #[Map] only to a declared property of the same name.
 * The values of the form and the response are stored whole, each when it is the source. The references have no #[Map]
 * for the model, since they are stored as related records.
 */
#[Map(source: DeviceRequestDetails::class)]
#[Map(source: DeviceRequestDraftForm::class)]
#[Map(target: DeviceRequestRequest::class)]
class Model
{
    #[Map(source: '[id]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'uuid', if: new SourceClass(DeviceRequestDraftForm::class))]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public string $uuid;

    #[Map(source: '[status]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public string $status = DeviceRequestStatus::DRAFT->value;

    #[Map(source: '[requisition]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public ?string $requestNumber = null;

    /**
     * Code of the type or UUID of the model of the device.
     */
    #[Map(source: '[id]', if: new SourceClass(DeviceRequestDetails::class), transform: [self::class, 'device'])]
    #[Map(source: 'deviceId', if: new SourceClass(DeviceRequestDraftForm::class))]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public string $deviceId;

    #[Map(source: '[quantity?][value]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'quantity', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'quantity'])]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public int|float|null $quantity = null;

    #[Map(source: '[program?][identifier][value]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'programId', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public ?string $programId = null;

    #[Map(source: '[note]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'note', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'filled'])]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public ?string $note = null;

    /**
     * Start of the period in the application timezone, which the model keeps it in.
     */
    #[Map(source: '[occurrence_period][start]', if: new SourceClass(DeviceRequestDetails::class), transform: [self::class, 'localTime'])]
    #[Map(source: 'startedAt', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'startedAt'])]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public ?string $startedAt = null;

    #[Map(source: '[occurrence_period][end?]', if: new SourceClass(DeviceRequestDetails::class), transform: [self::class, 'localTime'])]
    #[Map(source: 'endedAt', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'endedAt'])]
    #[Map(if: new TargetClass(DeviceRequestRequest::class))]
    public ?string $endedAt = null;

    /**
     * Values of the form, null when the device request is mapped from an eHealth response.
     *
     * @var array<string, mixed>|null
     */
    #[Map(source: 'uuid', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'payload'])]
    public ?array $requestPayload = null;

    /**
     * Response of eHealth, null when the device request is mapped from the form.
     *
     * @var array<string, mixed>|null
     */
    #[Map(source: '[id]', if: new SourceClass(DeviceRequestDetails::class), transform: [self::class, 'details'])]
    public ?array $remoteDetails = null;

    #[Map(source: '[intent]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'intent', if: new SourceClass(DeviceRequestDraftForm::class))]
    public string $intentCode;

    #[Map(source: '[priority]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'priority', if: new SourceClass(DeviceRequestDraftForm::class))]
    public ?string $priorityCode = null;

    /**
     * Activity of the care plan the device request is based on, null when it is issued separately.
     */
    #[Map(source: '[based_on]', if: new SourceClass(DeviceRequestDetails::class), transform: [self::class, 'remoteActivity'])]
    #[Map(source: 'basedOn', if: new SourceClass(DeviceRequestDraftForm::class), transform: [self::class, 'activity'])]
    public ?ReferenceModel $basedOnReference = null;

    #[Map(source: '[encounter]', if: new SourceClass(DeviceRequestDetails::class), transform: [ReferenceModel::class, 'map'])]
    #[Map(source: 'encounterUuid', if: new SourceClass(DeviceRequestDraftForm::class), transform: [ReferenceModel::class, 'encounter'])]
    public ReferenceModel $contextReference;

    /**
     * UUID of the patient the device request is issued for.
     */
    #[Map(source: '[subject][identifier][value]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'patientUuid', if: new SourceClass(DeviceRequestDraftForm::class))]
    public string $patientUuid;

    /**
     * UUID of the employee who issues the device request.
     */
    #[Map(source: '[requester][identifier][value]', if: new SourceClass(DeviceRequestDetails::class))]
    #[Map(source: 'requesterEmployeeUuid', if: new SourceClass(DeviceRequestDraftForm::class))]
    public string $requesterUuid;

    /**
     * Code of the type or UUID of the model of the device.
     *
     * @param  string  $id
     * @param  DeviceRequestDetails  $details
     * @return string
     */
    public static function device(string $id, DeviceRequestDetails $details): string
    {
        return $details['code_reference']['identifier']['value'] ?? $details['code']['coding'][0]['code'];
    }

    /**
     * Whole response of eHealth without the authentication method and the redemption code of the patient.
     *
     * @param  string  $id
     * @param  DeviceRequestDetails  $details
     * @return array<string, mixed>
     */
    public static function details(string $id, DeviceRequestDetails $details): array
    {
        return $details->except('urgent')->all();
    }

    /**
     * Content of the device request, which the lists of drafts show, with the values of the form a draft is filled with again.
     *
     * @param  string  $uuid
     * @param  DeviceRequestDraftForm  $form
     * @return array<string, mixed>
     */
    public static function payload(string $uuid, DeviceRequestDraftForm $form): array
    {
        $basedOn = array_column($form->basedOn, 'uuid', 'type');

        return [
            ...objectMapper()->map($form, Ehealth::class)->toArray(),
            'data' => [
                'uuid' => $uuid,
                'encounter_uuid' => $form->encounterUuid,
                'device_code_type' => $form->codeType,
                'device_code_system' => $form->deviceSystem,
                'device_id' => $form->deviceId,
                'device_name' => $form->deviceName,
                'program_id' => $form->programId,
                'quantity' => self::quantity($form->quantity),
                'quantity_code' => $form->quantityCode,
                'started_at' => LocalDateTime::toUtc($form->startedAt, $form->startTime),
                'ended_at' => LocalDateTime::toUtc($form->endedAt, $form->endTime),
                'inform_with' => $form->informWith,
                'auth_type' => $form->authType,
                'confirmed_phone' => $form->confirmedPhone,
                'reason_reference' => $form->reasonReference,
                'parameter_values' => $form->parameterValues,
                'parameter' => $form->parameter,
            ],
            'carePlanUuid' => $basedOn[ResourceType::CARE_PLAN->value] ?? null,
            'activityUuid' => $basedOn[ResourceType::ACTIVITY->value] ?? null,
        ];
    }

    /**
     * Value the user entered, null when the field is left empty.
     *
     * @param  string  $value
     * @return string|null
     */
    public static function filled(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    /**
     * Number of devices from the form, null when it is not limited.
     *
     * @param  int|float|string|null  $quantity
     * @return int|null
     */
    public static function quantity(int|float|string|null $quantity): ?int
    {
        return blank($quantity) ? null : (int) $quantity;
    }

    /**
     * Moment returned by eHealth in the application timezone, null when there is none.
     *
     * @param  string|null  $moment
     * @return string|null
     */
    public static function localTime(?string $moment): ?string
    {
        return $moment === null
            ? null
            : CarbonImmutable::parse($moment)->setTimezone(config('app.timezone'))->toDateTimeString();
    }

    /**
     * Start of the period from the form.
     *
     * @param  string  $startedAt
     * @param  DeviceRequestDraftForm  $form
     * @return string
     */
    public static function startedAt(string $startedAt, DeviceRequestDraftForm $form): string
    {
        return self::localTime(LocalDateTime::toUtc($startedAt, $form->startTime));
    }

    /**
     * End of the period from the form.
     *
     * @param  string  $endedAt
     * @param  DeviceRequestDraftForm  $form
     * @return string
     */
    public static function endedAt(string $endedAt, DeviceRequestDraftForm $form): string
    {
        return self::localTime(LocalDateTime::toUtc($endedAt, $form->endTime));
    }

    /**
     * Reference to the activity returned by eHealth.
     *
     * @param  list<array{identifier: array}>|null  $basedOn
     * @return ReferenceModel|null
     */
    public static function remoteActivity(?array $basedOn): ?ReferenceModel
    {
        return ReferenceModel::map(array_find(
            $basedOn ?? [],
            static fn(array $reference): bool => $reference['identifier']['type']['coding'][0]['code'] === ResourceType::ACTIVITY->value,
        ));
    }

    /**
     * Reference to the activity chosen in the form.
     *
     * @param  list<array{uuid: string, type: string}>  $basedOn
     * @return ReferenceModel|null
     */
    public static function activity(array $basedOn): ?ReferenceModel
    {
        return ReferenceModel::resources(array_values(array_filter(
            $basedOn,
            static fn(array $resource): bool => $resource['type'] === ResourceType::ACTIVITY->value,
        )))[0] ?? null;
    }
}
