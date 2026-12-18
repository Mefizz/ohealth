<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated data of one care plan activity with snake_case keys, as returned by eHealth.
 * Get by id, an item of a list and a request eHealth processes at once return the same fields.
 *
 * @extends Collection<string, mixed>
 */
class CarePlanActivityDetails extends Collection {}
