<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated data of one model of a medical device with snake_case keys, as returned by eHealth.
 * The program devices are returned for the medical program the models are searched by.
 *
 * @extends Collection<string, mixed>
 */
class DeviceDefinitionDetails extends Collection {}
