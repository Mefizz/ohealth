<?php

declare(strict_types=1);

namespace App\Livewire\CarePlan\Activity\Forms;

use App\Enums\CarePlanActivityKind;
use App\Enums\DeviceRequest\CodeType;
use App\Enums\ResourceType;
use App\Livewire\DeviceRequestRequest\Forms\DeviceRequestDraftForm;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;

/**
 * Draft of a care plan activity requesting a device by its type or its model.
 */
class CarePlanDeviceActivityForm extends CarePlanActivityDraftForm
{
    /**
     * Number of quantities offered to choose from.
     */
    protected const int QUANTITY_OPTIONS_LIMIT = 1000;

    /**
     * Whether the device is requested by its type or its model.
     *
     * @var string
     */
    public string $codeType = CodeType::CLASSIFICATION_TYPE->value;

    /**
     * Dictionary of the type of the device, empty when the device is requested by its model.
     *
     * @var string
     */
    #[Locked]
    public string $productSystem = '';

    public int|float|string|null $quantity = null;

    #[Locked]
    public string $quantitySystem = 'device_unit';

    /**
     * {@inheritDoc}
     */
    public function activityKind(): CarePlanActivityKind
    {
        return CarePlanActivityKind::DEVICE_REQUEST;
    }

    /**
     * {@inheritDoc}
     */
    public function requestedConcept(): array
    {
        return $this->isRequestedByModel() ? [] : ['system' => $this->productSystem, 'code' => $this->productId];
    }

    /**
     * Whether the device is requested by its model.
     *
     * @return bool
     */
    public function isRequestedByModel(): bool
    {
        return $this->codeType === CodeType::DEVICE_DEFINITION->value;
    }

    /**
     * Ways to request a device the medical program allows.
     *
     * @return list<string>
     */
    public function codeTypes(): array
    {
        $program = $this->programId === '' ? null : dictionary()->medicalPrograms()->firstWhere('id', $this->programId);

        return data_get($program, 'medical_program_settings.device_request_allowed_code_types')
            ?: array_column(CodeType::cases(), 'value');
    }

    /**
     * Request the device by the only way the medical program allows, when there is one.
     *
     * @return void
     */
    public function fillCodeType(): void
    {
        $codeTypes = $this->codeTypes();

        if (!in_array($this->codeType, $codeTypes, true)) {
            $this->codeType = $codeTypes[0];
        }
    }

    /**
     * Types of devices that can be requested, keyed by the dictionary and the code.
     *
     * @return array<string, array{system: string, code: string, label: string}>
     */
    public function deviceTypes(): array
    {
        return dictionary()->dictionaryConfigurations()
            ->allowedValues(DeviceRequestDraftForm::PROGRAM_TYPES, dictionary()->basics());
    }

    /**
     * Whether a device can be requested, which takes at least one of its types to be allowed.
     *
     * @param  list<array{system: string, code: string}>  $types
     * @return bool
     */
    public function isPermitted(array $types): bool
    {
        $keys = array_map(static fn(array $type): string => $type['system'] . '|' . $type['code'], $types);

        return array_intersect_key($this->deviceTypes(), array_flip($keys)) !== [];
    }

    /**
     * Request the device of the type.
     *
     * @param  array{system: string, code: string}  $type
     * @return void
     */
    public function fillType(array $type): void
    {
        $this->productSystem = $type['system'];
        $this->productId = $type['code'];
    }

    /**
     * Request the model of a device.
     *
     * @param  string  $modelId
     * @return void
     */
    public function fillModel(string $modelId): void
    {
        $this->productId = $modelId;
        $this->productType = ResourceType::DEVICE_DEFINITION->value;
    }

    /**
     * Forget the requested device along with the quantity that depends on it.
     *
     * @return void
     */
    public function clearDevice(): void
    {
        $this->reset('productId', 'productType', 'productSystem', 'quantity', 'quantityCode');
    }

    /**
     * Units the quantity can be counted in: the ones of the packages or all of them when there are no packages.
     *
     * @param  array{packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}|null  $device
     * @return array<int|string, string>
     */
    public function quantityUnits(?array $device): array
    {
        $dictionaries = dictionary()->basics();
        $units = $dictionaries->contains('name', $this->quantitySystem)
            ? $dictionaries->byName($this->quantitySystem)->flattenedChildValues()->all()
            : [];
        $packageUnits = array_column($device['packages'] ?? [], 'unit', 'unit');

        return $packageUnits === [] ? $units : [...$packageUnits, ...array_intersect_key($units, $packageUnits)];
    }

    /**
     * Count the quantity in the units of the packages. A model requested without a medical program is planned in the
     * quantity of its package until another one is entered.
     *
     * @param  array{packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}  $device
     * @return void
     */
    public function fillQuantity(array $device): void
    {
        $units = array_map(strval(...), array_keys($this->quantityUnits($device)));

        if (!in_array($this->quantityCode, $units, true)) {
            $this->quantityCode = $units[0] ?? '';
        }

        if ($this->programId === '') {
            $this->quantity ??= $device['packages'][0]['count'] ?? null;
        }
    }

    /**
     * Quantities the device can be planned in under the medical program: whole packages that do not exceed the daily
     * limit of the program for the days of the activity.
     *
     * @param  array{packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}|null  $device
     * @return list<int>
     */
    public function quantityOptions(?array $device): array
    {
        $options = [];

        foreach ($this->programId === '' ? [] : ($device['packages'] ?? []) as $package) {
            if ($package['unit'] !== $this->quantityCode) {
                continue;
            }

            $largest = $package['count'] * self::QUANTITY_OPTIONS_LIMIT;
            $limit = $package['maxDailyCount'] === null
                ? $largest
                : min($largest, $package['maxDailyCount'] * $this->plannedDays());

            for ($quantity = $package['count']; $quantity <= $limit; $quantity += $package['count']) {
                $options[$quantity] = $quantity;
            }
        }

        ksort($options);

        return array_slice(array_values($options), 0, self::QUANTITY_OPTIONS_LIMIT);
    }

    /**
     * Rules the device replaces the common ones with. The quantity is optional only for a type without a medical program.
     *
     * @param  array{types: list<array{system: string, code: string}>, packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}|null  $device  Null when eHealth does not return it
     * @return array
     */
    public function rulesForDevice(?array $device): array
    {
        $isWithProgram = $this->programId !== '';
        $packageCount = $device['packages'][0]['count'] ?? null;

        return [
            'codeType' => ['required', Rule::in($this->codeTypes())],
            'productId' => ['required', 'string', $this->availableDevice($device)],
            'quantity' => [
                Rule::requiredIf($isWithProgram || $this->isRequestedByModel()),
                'nullable',
                'integer',
                'min:1',
                ...($isWithProgram ? [Rule::in($this->quantityOptions($device))] : []),
                ...(!$isWithProgram && $packageCount !== null ? ['multiple_of:' . $packageCount] : []),
            ],
            'quantityCode' => [
                'required_with:quantity',
                'nullable',
                Rule::in(array_map(strval(...), array_keys($this->quantityUnits($device)))),
            ],
        ];
    }

    /**
     * Refuse the device that is not loaded from eHealth, can not be prescribed or is not covered by the medical program.
     *
     * @param  array{types: list<array{system: string, code: string}>, packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}|null  $device
     * @return Closure(string, mixed, Closure): void
     */
    protected function availableDevice(?array $device): Closure
    {
        return function (string $attribute, mixed $productId, Closure $fail) use ($device): void {
            if ($device === null) {
                $fail(__('device-requests.validation.model_outside_catalog'));
            } elseif (!$this->isPermitted($device['types'])) {
                $fail(__('device-requests.validation.type_not_prescribable'));
            } elseif ($this->programId !== '' && $device['packages'] === []) {
                $fail(__('care-plan.device_care_plan_activity_not_allowed'));
            }
        };
    }

    /**
     * Number of days of the activity, the first and the last ones included. Zero when the period is not set.
     *
     * @return int
     */
    protected function plannedDays(): int
    {
        $format = config('app.date_format');

        if (
            !CarbonImmutable::canBeCreatedFromFormat($this->startedAt, $format)
            || !CarbonImmutable::canBeCreatedFromFormat($this->endedAt, $format)
        ) {
            return 0;
        }

        $days = CarbonImmutable::createFromFormat('!' . $format, $this->startedAt, 'UTC')
            ->diffInDays(CarbonImmutable::createFromFormat('!' . $format, $this->endedAt, 'UTC'));

        return $days < 0 ? 0 : (int) $days + 1;
    }

    /**
     * {@inheritDoc}
     */
    protected function validationAttributes(): array
    {
        return [
            ...parent::validationAttributes(),
            'productId' => __('care-plan.medical_device'),
            'codeType' => __('device-requests.form.device_selection'),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function messages(): array
    {
        return [
            ...parent::messages(),
            'codeType.in' => __('device-requests.validation.selection_disallowed'),
            'quantity.in' => __('care-plan.device_quantity_outside_options'),
            'quantity.multiple_of' => __('care-plan.device_quantity_packaging', ['count' => ':value']),
        ];
    }
}
