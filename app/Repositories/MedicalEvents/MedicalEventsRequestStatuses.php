<?php

declare(strict_types=1);

namespace App\Repositories\MedicalEvents;

final class MedicalEventsRequestStatuses
{
    /**
     * Statuses excluded when calculating remaining quantity for an activity.
     *
     * @var list<string>
     */
    public const EXCLUDED_FROM_ISSUED_SUM = [
        'draft',
        'new',
        'cancelled',
        'rejected',
        'declined',
        'entered-in-error',
        'entered_in_error',
        'expired',
        'DRAFT',
        'NEW',
        'CANCELLED',
        'REJECTED',
        'DECLINED',
        'ENTERED-IN-ERROR',
        'ENTERED_IN_ERROR',
        'EXPIRED',
    ];

    /**
     * Statuses excluded when calculating the quantity left for new requests: drafts and unsigned requests take it too.
     *
     * @var list<string>
     */
    public const array EXCLUDED_FROM_RESERVED_SUM = [
        'cancelled',
        'rejected',
        'declined',
        'entered-in-error',
        'entered_in_error',
        'expired',
        'CANCELLED',
        'REJECTED',
        'DECLINED',
        'ENTERED-IN-ERROR',
        'ENTERED_IN_ERROR',
        'EXPIRED',
    ];
}
