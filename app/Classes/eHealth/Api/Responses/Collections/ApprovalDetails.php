<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated data of one approval with snake_case keys, as returned by eHealth.
 * Get by id and a request eHealth processes at once return the whole approval, an item of a list may hold only a part of
 * its fields, and the response to a confirmation may be empty.
 *
 * @extends Collection<string, mixed>
 */
class ApprovalDetails extends Collection {}
