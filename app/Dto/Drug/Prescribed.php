<?php

declare(strict_types=1);

namespace App\Dto\Drug;

use App\Classes\eHealth\Api\Responses\Collections\DrugDetails;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Medication of a validated eHealth response mapped to the values a prescription is limited by.
 * eHealth sends zero instead of a limit it does not set, so such a limit is null.
 */
#[Map(source: DrugDetails::class)]
class Prescribed
{
    #[Map(source: '[id]')]
    public string $uuid;

    #[Map(source: '[name]')]
    public string $name;

    #[Map(source: '[ingredients]', transform: [self::class, 'ingredientNames'])]
    public string $ingredients;

    /**
     * Unit the quantity and the doses are counted in.
     */
    #[Map(source: '[ingredients]', transform: [self::class, 'unit'])]
    public string $unit;

    /**
     * Maintenance daily dose.
     */
    #[Map(source: '[daily_dosage?]', transform: [self::class, 'limit'])]
    public ?float $dailyDosage = null;

    #[Map(source: '[program_medications?]', transform: [self::class, 'maxDailyDosage'])]
    public ?float $maxDailyDosage = null;

    #[Map(source: '[packages?]', transform: [self::class, 'maxQuantity'])]
    public ?float $maxQuantity = null;

    /**
     * Quantities the medication can be sold in, the smallest first.
     *
     * @var list<float>
     */
    #[Map(source: '[packages?]', transform: [self::class, 'packageQuantities'])]
    public array $packageQuantities = [];

    /**
     * Volumes of the primary package, the smallest first.
     *
     * @var list<float>
     */
    #[Map(source: '[packages?]', transform: [self::class, 'containerVolumes'])]
    public array $containerVolumes = [];

    /**
     * Unit the volumes of the primary package are counted in.
     */
    #[Map(source: '[packages?]', transform: [self::class, 'containerUnit'])]
    public string $containerUnit = '';

    /**
     * Names of the ingredients.
     *
     * @param  list<array{name: string}>  $ingredients
     * @return string
     */
    public static function ingredientNames(array $ingredients): string
    {
        return implode(', ', array_column($ingredients, 'name'));
    }

    /**
     * Unit the dosage of the ingredients is given per.
     *
     * @param  list<array{dosage: array{denumerator_unit: string}}>  $ingredients
     * @return string
     */
    public static function unit(array $ingredients): string
    {
        return $ingredients[0]['dosage']['denumerator_unit'];
    }

    /**
     * Limit set by eHealth, null when there is none.
     *
     * @param  int|float|string|null  $limit
     * @return float|null
     */
    public static function limit(int|float|string|null $limit): ?float
    {
        return (float) $limit > 0 ? (float) $limit : null;
    }

    /**
     * The highest maximum daily dose of the medical program.
     *
     * @param  list<array{max_daily_dosage?: int|float|string|null}>|null  $programMedications
     * @return float|null
     */
    public static function maxDailyDosage(?array $programMedications): ?float
    {
        return self::limit(max([0, ...array_column($programMedications ?? [], 'max_daily_dosage')]));
    }

    /**
     * The highest quantity eHealth accepts in one prescription.
     *
     * @param  list<array{max_request_dosage?: int|float|string|null}>|null  $packages
     * @return float|null
     */
    public static function maxQuantity(?array $packages): ?float
    {
        return self::limit(max([0, ...array_column($packages ?? [], 'max_request_dosage')]));
    }

    /**
     * Smallest quantities the packages can be sold in.
     *
     * @param  list<array{package_min_qty?: int|float|string|null}>|null  $packages
     * @return list<float>
     */
    public static function packageQuantities(?array $packages): array
    {
        return self::sorted(array_column($packages ?? [], 'package_min_qty'));
    }

    /**
     * Volumes of the primary packages.
     *
     * @param  list<array{container_dosage?: array|null}>|null  $packages
     * @return list<float>
     */
    public static function containerVolumes(?array $packages): array
    {
        return self::sorted(array_map(
            static fn(array $package): mixed => $package['container_dosage']['numerator_value'] ?? null,
            $packages ?? [],
        ));
    }

    /**
     * Unit of the primary packages, an empty string when the medication has no packages.
     *
     * @param  list<array{container_dosage?: array|null}>|null  $packages
     * @return string
     */
    public static function containerUnit(?array $packages): string
    {
        return (string) ($packages[0]['container_dosage']['numerator_unit'] ?? '');
    }

    /**
     * Distinct positive numbers in ascending order.
     *
     * @param  list<int|float|string|null>  $numbers
     * @return list<float>
     */
    protected static function sorted(array $numbers): array
    {
        $numbers = array_values(array_unique(array_filter(array_map(floatval(...), $numbers), static fn(float $number): bool => $number > 0)));
        sort($numbers);

        return $numbers;
    }
}
