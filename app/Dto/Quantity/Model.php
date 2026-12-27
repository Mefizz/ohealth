<?php

declare(strict_types=1);

namespace App\Dto\Quantity;

use App\Models\MedicalEvents\Sql\Quantity;
use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

/**
 * Quantity from a validated eHealth response mapped to database attributes.
 * Every property has a #[Map], since Eloquent attributes are not declared properties
 * and the mapper copies a property without #[Map] only to a declared property of the same name.
 */
#[Map(target: Quantity::class)]
class Model
{
    #[Map(if: new TargetClass(Quantity::class))]
    public int|float $value;

    #[Map(if: new TargetClass(Quantity::class))]
    public ?string $comparator = null;

    #[Map(if: new TargetClass(Quantity::class))]
    public ?string $unit = null;

    #[Map(if: new TargetClass(Quantity::class))]
    public ?string $system = null;

    #[Map(if: new TargetClass(Quantity::class))]
    public ?string $code = null;

    /**
     * Quantity from a validated eHealth response, null when the response has none.
     *
     * @param  array{value: int|float, comparator?: string|null, unit?: string|null, system?: string|null, code?: string|null}|null  $quantity
     * @return self|null
     */
    public static function map(?array $quantity): ?self
    {
        if (empty($quantity)) {
            return null;
        }

        $model = new self();
        $model->value = $quantity['value'];
        $model->comparator = $quantity['comparator'] ?? null;
        $model->unit = $quantity['unit'] ?? null;
        $model->system = $quantity['system'] ?? null;
        $model->code = $quantity['code'] ?? null;

        return $model;
    }

    /**
     * Quantity as database attributes.
     *
     * @return array{value: int|float, comparator: string|null, unit: string|null, system: string|null, code: string|null}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'comparator' => $this->comparator,
            'unit' => $this->unit,
            'system' => $this->system,
            'code' => $this->code,
        ];
    }
}
