<?php

declare(strict_types=1);

namespace App\Enums\Medication;

/**
 * Statuses of a medication dispense in eHealth.
 */
enum MedicationDispenseStatus: string
{
    case NEW = 'NEW';
    case PROCESSED = 'PROCESSED';
    case REJECTED = 'REJECTED';
    case EXPIRED = 'EXPIRED';
}
