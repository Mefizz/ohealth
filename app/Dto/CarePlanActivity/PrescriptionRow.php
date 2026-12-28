<?php

declare(strict_types=1);

namespace App\Dto\CarePlanActivity;

use App\Dto\CarePlan\RegistryRow;
use App\Models\MedicalEvents\Sql\Medications\MedicationRequestRequest;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Stored prescription, or the request to issue it, mapped to the values shown on the page of the activity it is based on.
 */
#[Map(source: MedicationRequestRequest::class)]
class PrescriptionRow
{
    #[Map(source: '[id]')]
    public int $id;

    #[Map(source: '[uuid]')]
    public string $uuid;

    #[Map(source: '[status]')]
    public ?string $status = null;

    #[Map(source: '[requestNumber]')]
    public ?string $requestNumber = null;

    #[Map(source: '[medicationQty]', transform: [self::class, 'quantity'])]
    public float $quantity = 0;

    #[Map(source: '[id]', transform: [self::class, 'period'])]
    public ?string $period = null;

    #[Map(source: '[id]', transform: [self::class, 'isIssued'])]
    public bool $isIssued;

    #[Map(if: false)]
    public ?int $encounterId = null;

    /**
     * Requested quantity of the medication.
     *
     * @param  string|float|null  $quantity
     * @return float
     */
    public static function quantity(string|float|null $quantity): float
    {
        return (float) $quantity;
    }

    /**
     * Period the prescription is valid in, null when it has no start or no end.
     *
     * @param  int  $id
     * @param  MedicationRequestRequest  $request
     * @return string|null
     */
    public static function period(int $id, MedicationRequestRequest $request): ?string
    {
        return $request->startedAt === null || $request->endedAt === null
            ? null
            : RegistryRow::date($request->startedAt) . ' — ' . RegistryRow::date($request->endedAt);
    }

    /**
     * Whether the prescription is created in eHealth.
     *
     * @param  int  $id
     * @param  MedicationRequestRequest  $request
     * @return bool
     */
    public static function isIssued(int $id, MedicationRequestRequest $request): bool
    {
        return $request->prescriptionUuid() !== null;
    }
}
