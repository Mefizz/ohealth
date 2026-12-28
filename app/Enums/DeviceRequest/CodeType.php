<?php

declare(strict_types=1);

namespace App\Enums\DeviceRequest;

/**
 * Ways a medical device is requested, as listed in `device_request_allowed_code_types` of a medical program.
 */
enum CodeType: string
{
    case CLASSIFICATION_TYPE = 'CLASSIFICATION_TYPE';
    case DEVICE_DEFINITION = 'DEVICE_DEFINITION';

    /**
     * Localized name of the way the device is requested.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::CLASSIFICATION_TYPE => __('device-requests.form.by_type'),
            self::DEVICE_DEFINITION => __('device-requests.form.by_model'),
        };
    }
}
