<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Result of checking whether a medical program can be used for the request.
 */
enum ProgramQualificationStatus: string
{
    case VALID = 'VALID';
    case INVALID = 'INVALID';
}
