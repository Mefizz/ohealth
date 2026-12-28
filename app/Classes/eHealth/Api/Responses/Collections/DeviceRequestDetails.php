<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated data of one device request with snake_case keys, as returned by eHealth.
 * Only the request by id has the remaining quantity.
 *
 * @extends Collection<string, mixed>
 */
class DeviceRequestDetails extends Collection {}
