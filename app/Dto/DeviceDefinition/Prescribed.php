<?php

declare(strict_types=1);

namespace App\Dto\DeviceDefinition;

use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionDetails;
use Carbon\CarbonImmutable;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Model of a medical device from a validated eHealth response mapped to the values a device request is limited by.
 * The conditions of a medical program are returned only for the models searched by the program.
 */
#[Map(source: DeviceDefinitionDetails::class)]
class Prescribed
{
    #[Map(source: '[id]')]
    public string $uuid;

    #[Map(source: '[device_names]', transform: [self::class, 'name'])]
    public string $name;

    #[Map(source: '[model_number?]')]
    public ?string $modelNumber = null;

    #[Map(source: '[is_active]')]
    public bool $isActive;

    /**
     * Types the model belongs to.
     *
     * @var list<array{system: string, code: string}>
     */
    #[Map(source: '[classification_types]')]
    public array $types;

    /**
     * Number of devices in a package and the unit they are counted in, null when the model is not sold in packages.
     *
     * @var array{count: int, unit: string}|null
     */
    #[Map(source: '[packaging?]', transform: [self::class, 'package'])]
    public ?array $package = null;

    /**
     * Whether the medical program the model was searched by pays for its requests today.
     */
    #[Map(source: '[program_devices?]', transform: [self::class, 'isPaid'])]
    public bool $isPaidByProgram = false;

    /**
     * Highest number of devices a day the medical program pays for, null when it sets no limit.
     */
    #[Map(source: '[program_devices?]', transform: [self::class, 'maxDailyCount'])]
    public ?float $maxDailyCount = null;

    /**
     * Whether care plan activities can request the model under the medical program it was searched by today.
     */
    #[Map(source: '[program_devices?]', transform: [self::class, 'isPlannable'])]
    public bool $isPlannable = false;

    /**
     * Highest number of devices a day care plan activities can request, null when the medical program sets no limit.
     */
    #[Map(source: '[program_devices?]', transform: [self::class, 'maxPlannedDailyCount'])]
    public ?float $maxPlannedDailyCount = null;

    /**
     * Properties of the model, each with its type and one of the values.
     *
     * @var list<array<string, mixed>>
     */
    #[Map(source: '[properties?]', transform: [self::class, 'properties'])]
    public array $properties = [];

    /**
     * First of the names of the model.
     *
     * @param  list<array{name: string}>  $names
     * @return string
     */
    public static function name(array $names): string
    {
        return $names[0]['name'];
    }

    /**
     * Package of the model, null when it is not described.
     *
     * @param  array{packaging_count: int|float|string, packaging_unit: string}|null  $packaging
     * @return array{count: int, unit: string}|null
     */
    public static function package(?array $packaging): ?array
    {
        return (int) ($packaging['packaging_count'] ?? 0) > 0
            ? ['count' => (int) $packaging['packaging_count'], 'unit' => strtolower($packaging['packaging_unit'])]
            : null;
    }

    /**
     * Whether device requests of the medical program are allowed for the model today.
     *
     * @param  list<array<string, mixed>>|null  $programDevices
     * @return bool
     */
    public static function isPaid(?array $programDevices): bool
    {
        return self::currentProgramDevice($programDevices) !== null;
    }

    /**
     * Daily limit of the medical program for the model.
     *
     * @param  list<array<string, mixed>>|null  $programDevices
     * @return float|null
     */
    public static function maxDailyCount(?array $programDevices): ?float
    {
        $limit = self::currentProgramDevice($programDevices)['max_daily_count'] ?? null;

        return $limit === null ? null : (float) $limit;
    }

    /**
     * Whether care plan activities of the medical program are allowed for the model today.
     *
     * @param  list<array<string, mixed>>|null  $programDevices
     * @return bool
     */
    public static function isPlannable(?array $programDevices): bool
    {
        return self::currentProgramDevice($programDevices, 'care_plan_activity_allowed') !== null;
    }

    /**
     * Daily limit of the medical program for the care plan activities requesting the model.
     *
     * @param  list<array<string, mixed>>|null  $programDevices
     * @return float|null
     */
    public static function maxPlannedDailyCount(?array $programDevices): ?float
    {
        $limit = self::currentProgramDevice($programDevices, 'care_plan_activity_allowed')['max_daily_count'] ?? null;

        return $limit === null ? null : (float) $limit;
    }

    /**
     * Properties of the model, an empty list when it has none.
     *
     * @param  list<array<string, mixed>>|null  $properties
     * @return list<array<string, mixed>>
     */
    public static function properties(?array $properties): array
    {
        return $properties ?? [];
    }

    /**
     * Conditions of the medical program that give the permission and are in force today, null when there are none.
     *
     * @param  list<array<string, mixed>>|null  $programDevices
     * @param  string  $permission  Field allowing device requests or care plan activities
     * @return array<string, mixed>|null
     */
    protected static function currentProgramDevice(?array $programDevices, string $permission = 'device_request_allowed'): ?array
    {
        $today = CarbonImmutable::today(config('app.timezone'))->toDateString();

        return array_find(
            $programDevices ?? [],
            static fn(array $programDevice): bool => ($programDevice[$permission] ?? false)
                && ($programDevice['start_date'] ?? $today) <= $today
                && ($programDevice['end_date'] ?? $today) >= $today,
        );
    }
}
