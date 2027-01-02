<?php

declare(strict_types=1);

namespace App\Dto\Transform;

/**
 * Date without time for #[Map]: the application format in forms, Y-m-d in eHealth requests.
 */
class LocalDate
{
    /**
     * Date in the application format, null for an empty value.
     *
     * @param  string|null  $date
     * @return string|null
     */
    public static function toForm(?string $date): ?string
    {
        return convertToAppDateFormat($date) ?: null;
    }

    /**
     * Date in the Y-m-d format, null for an empty or invalid value.
     *
     * @param  string|null  $date
     * @return string|null
     */
    public static function toIso(?string $date): ?string
    {
        return toIsoDate($date);
    }
}
