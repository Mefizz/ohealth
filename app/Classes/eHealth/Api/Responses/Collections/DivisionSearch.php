<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated page of the divisions found in the public registry.
 *
 * @extends Collection<int, array{uuid: string, name: string, type: string}>
 */
class DivisionSearch extends Collection {}
