<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated item of a Get Employee details section: a document, an education, a speciality,
 * a qualification or a science degree, with snake_case keys.
 *
 * @extends Collection<string, mixed>
 */
class EmployeeDetailsItem extends Collection
{
}
