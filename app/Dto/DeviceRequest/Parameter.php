<?php

declare(strict_types=1);

namespace App\Dto\DeviceRequest;

use Brick\Math\BigDecimal;

/**
 * Parameter of a requested device: its code and one of the values described by its type.
 */
class Parameter
{
    /**
     * Dictionary of the units of measured values.
     */
    public const string UNIT_SYSTEM = 'eHealth/ucum/units';

    /**
     * Parameter with the value entered in the form in the format expected by the eHealth API.
     *
     * @param  array{system: string, code: string, type: string, dictionary: string|null}  $definition
     * @param  string|array  $value
     * @return array<string, mixed>
     */
    public static function map(array $definition, string|array $value): array
    {
        return [
            'code' => ['coding' => [['system' => $definition['system'], 'code' => $definition['code']]]],
            ...match ($definition['type']) {
                'boolean' => ['value_boolean' => $value === '1'],
                'codeable_concept' => ['value_codeable_concept' => ['coding' => [['system' => $definition['dictionary'], 'code' => $value]]]],
                'quantity' => ['value_quantity' => self::quantity($value)],
                'range' => ['value_range' => ['low' => self::quantity($value['low']), 'high' => self::quantity($value['high'])]],
                default => ['value_string' => $value],
            },
        ];
    }

    /**
     * Parameter with its value replaced by the equal one of the properties of the model, which is sent as the model has it.
     * Null when none of the properties has the value.
     *
     * @param  array<string, mixed>  $parameter
     * @param  list<array<string, mixed>>  $properties
     * @return array<string, mixed>|null
     */
    public static function fromProperty(array $parameter, array $properties): ?array
    {
        $field = array_find(array_keys($parameter), static fn(string $key): bool => str_starts_with($key, 'value_'));
        $property = array_find(
            $properties,
            static fn(array $property): bool => isset($property[$field])
                && self::comparable($property[$field]) === self::comparable($parameter[$field]),
        );

        return $property === null ? null : [...$parameter, $field => $property[$field]];
    }

    /**
     * Measured value with its unit.
     *
     * @param  array{value: int|float|string, code: string}  $value
     * @return array{value: int|float, code: string, system: string}
     */
    protected static function quantity(array $value): array
    {
        return ['value' => $value['value'] + 0, 'code' => $value['code'], 'system' => self::UNIT_SYSTEM];
    }

    /**
     * Value without the texts that do not affect its meaning, with the numbers written the same way.
     *
     * @param  mixed  $value
     * @return mixed
     */
    protected static function comparable(mixed $value): mixed
    {
        if (is_int($value) || is_float($value)) {
            return (string) BigDecimal::of((string) $value)->strippedOfTrailingZeros();
        }

        if (!is_array($value)) {
            return $value;
        }

        $parts = array_map(
            self::comparable(...),
            array_filter(array_diff_key($value, array_flip(['text', 'unit', 'display'])), static fn(mixed $part): bool => $part !== null),
        );
        ksort($parts);

        return $parts;
    }
}
