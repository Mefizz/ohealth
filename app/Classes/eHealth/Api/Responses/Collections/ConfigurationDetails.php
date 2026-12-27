<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Responses\Collections;

use Illuminate\Support\Collection;

/**
 * Validated configuration of eHealth with snake_case keys. The settings are decoded.
 *
 * @extends Collection<string, mixed>
 */
class ConfigurationDetails extends Collection {}
