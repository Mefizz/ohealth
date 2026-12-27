<?php

declare(strict_types=1);

namespace App\Enums\MedicalEvents;

/**
 * What a request about an approval of a care plan asks eHealth to do, kept with the job of the request.
 */
enum ApprovalOperation: string
{
    /** Creation of an approval the patient confirms with a code or with documents */
    case REQUEST = 'request';

    /** Confirmation by the patient */
    case CONFIRMATION = 'confirmation';

    /** Creation of an approval of an inpatient care plan, which the patient does not confirm */
    case INPATIENT_ACCESS = 'inpatientAccess';

    /** Confirmation of the approval of an inpatient care plan */
    case INPATIENT_CONFIRMATION = 'inpatientConfirmation';

    case RESEND_SMS = 'resendSms';

    case CANCEL = 'cancel';

    /**
     * Whether the queue sends the request, since no answer of the patient is needed.
     *
     * @return bool
     */
    public function isInpatient(): bool
    {
        return in_array($this, [self::INPATIENT_ACCESS, self::INPATIENT_CONFIRMATION], true);
    }

    /**
     * Whether the request confirms an approval that is already created.
     *
     * @return bool
     */
    public function isConfirmation(): bool
    {
        return in_array($this, [self::CONFIRMATION, self::INPATIENT_CONFIRMATION], true);
    }

    /**
     * Whether the request leads to the access, unlike a resent SMS and a cancellation.
     *
     * @return bool
     */
    public function grantsAccess(): bool
    {
        return !in_array($this, [self::RESEND_SMS, self::CANCEL], true);
    }
}
