<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated data of one service request with snake_case keys, as returned by eHealth.
 * Get by id, an item of a list and a request eHealth processes at once return the same fields.
 * Only an item of the search by requisition has the identity of the patient.
 *
 * @extends Collection<string, mixed>
 */
class ServiceRequestDetails extends Collection {}
