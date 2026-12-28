<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\ServiceRequest\RegistryRow;
use App\Enums\CarePlanActivityKind;
use App\Enums\Person\ServiceRequestStatus;
use App\Models\MedicalEvents\Sql\DeviceRequestRequest;
use App\Models\MedicalEvents\Sql\ServiceRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\SourceClass;

/**
 * Stored service request or device request mapped to the values shown on the page of the activity it is based on.
 */
#[Map(source: ServiceRequestRequest::class)]
#[Map(source: DeviceRequestRequest::class)]
class ReferralRow
{
    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[uuid]', transform: [self::class, 'kind'])]
    public string $kind;

    #[Map(source: '[requestNumber]')]
    public ?string $requestNumber = null;

    #[Map(source: '[status]', transform: [ServiceRequestStatus::class, 'resolve'])]
    public ?ServiceRequestStatus $status = null;

    #[Map(source: '[status]', transform: [ServiceRequestStatus::class, 'labelFor'])]
    public string $statusLabel;

    #[Map(source: '[status]', transform: [ServiceRequestStatus::class, 'colorFor'])]
    public string $statusBadge;

    #[Map(source: '[serviceId]', if: new SourceClass(ServiceRequestRequest::class))]
    #[Map(source: '[deviceId]', if: new SourceClass(DeviceRequestRequest::class))]
    public ?string $productCode = null;

    #[Map(source: '[quantity]')]
    public ?string $quantity = null;

    #[Map(source: '[category]', transform: [RegistryRow::class, 'categoryLabel'])]
    public string $categoryLabel;

    #[Map(source: '[priority]', transform: [RegistryRow::class, 'priorityLabel'])]
    public string $priorityLabel;

    #[Map(source: '[uuid]', transform: [self::class, 'period'])]
    public ?string $period = null;

    #[Map(source: '[employee?][fullName]')]
    public ?string $employeeName = null;

    #[Map(source: '[note]')]
    public ?string $note = null;

    /**
     * Kind of the activity the request can be based on.
     *
     * @param  string  $uuid
     * @param  ServiceRequestRequest|DeviceRequestRequest  $request
     * @return string
     */
    public static function kind(string $uuid, ServiceRequestRequest|DeviceRequestRequest $request): string
    {
        return ($request instanceof ServiceRequestRequest
            ? CarePlanActivityKind::SERVICE_REQUEST
            : CarePlanActivityKind::DEVICE_REQUEST)->value;
    }

    /**
     * Period the request is valid in, null when it has no start or no end.
     *
     * @param  string  $uuid
     * @param  ServiceRequestRequest|DeviceRequestRequest  $request
     * @return string|null
     */
    public static function period(string $uuid, ServiceRequestRequest|DeviceRequestRequest $request): ?string
    {
        if ($request->startedAt === null || $request->endedAt === null) {
            return null;
        }

        $format = config('app.date_format') . ($request instanceof ServiceRequestRequest ? ' H:i' : '');

        return __('care-plan.referral_valid_period', [
            'start' => $request->startedAt->format($format),
            'end' => $request->endedAt->format($format),
        ]);
    }
}
