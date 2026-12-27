<?php

declare(strict_types=1);

namespace App\Livewire\DeviceRequestRequest\Forms;

use App\Dto\DeviceRequest\Parameter;
use App\Dto\ServiceRequest\DraftForm as ServiceRequestDraftFormData;
use App\Enums\CarePlanActivityKind;
use App\Enums\DeviceRequest\CodeType;
use App\Enums\ResourceType;
use App\Livewire\ClinicalRequest\Forms\ClinicalRequestDraftForm;
use App\Models\CarePlanActivity;
use App\Models\MedicalEvents\Sql\Identifier;
use App\Repositories\Repository;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Livewire\Attributes\Locked;

/**
 * Draft of a device request: a medical device requested by its type or its model with the parameters it has to have.
 */
class DeviceRequestDraftForm extends ClinicalRequestDraftForm
{
    /**
     * Dictionary of the parameters any device can be requested with.
     */
    public const string PARAMETER_SYSTEM = 'device_request_code_parameter';

    /**
     * Configuration listing the types of devices requested under a medical program.
     */
    protected const string PROGRAM_TYPES = 'prescribable_device_codes';

    /**
     * Configuration listing the assistive devices, which are requested without a medical program.
     */
    protected const string ASSISTIVE_TYPES = 'assistive_devices';

    /**
     * Number of quantities offered to choose from.
     */
    protected const int QUANTITY_OPTIONS_LIMIT = 1000;

    /**
     * Resources a device can be requested because of.
     *
     * @var list<string>
     */
    protected const array REASON_TYPES = [
        ResourceType::CONDITION->value,
        ResourceType::OBSERVATION->value,
        ResourceType::DIAGNOSTIC_REPORT->value,
    ];

    #[Locked]
    public string $intent = 'order';

    #[Locked]
    public string $priority = 'routine';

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
    public string $deviceSystem = '';

    /**
     * Code of the type or UUID of the model of the device.
     *
     * @var string
     */
    #[Locked]
    public string $deviceId = '';

    #[Locked]
    public string $deviceName = '';

    public int|float|string|null $quantity = null;

    #[Locked]
    public string $quantitySystem = 'device_unit';

    /**
     * Medical records the device is requested because of.
     *
     * @var list<array{uuid: string, type: string}>
     */
    public array $reasonReference = [];

    /**
     * Entered values of the parameters, keyed by the dictionary and the code of a parameter.
     *
     * @var array<string, string|array>
     */
    public array $parameterValues = [];

    /**
     * Parameters in the format expected by the eHealth API, filled from the entered values.
     *
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $parameter = [];

    /**
     * Type of the authentication method the patient is informed with.
     *
     * @var string
     */
    #[Locked]
    public string $authType = '';

    /**
     * Phone number the patient has confirmed, empty until then.
     *
     * @var string
     */
    #[Locked]
    public string $confirmedPhone = '';

    public string $note = '';

    /**
     * Device requests are based on the activities that request devices.
     *
     * @return CarePlanActivityKind
     */
    public function activityKind(): CarePlanActivityKind
    {
        return CarePlanActivityKind::DEVICE_REQUEST;
    }

    /**
     * Requested model of the device.
     *
     * @return array{uuid: string, type: string}
     */
    public function requestedProduct(): array
    {
        return ['uuid' => $this->deviceId, 'type' => ResourceType::DEVICE_DEFINITION->value];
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
     * Request the device of the activity.
     *
     * @param  CarePlanActivity  $activity
     * @return void
     */
    public function fillFromActivity(CarePlanActivity $activity): void
    {
        $this->fill($this->deviceOf($activity));

        $this->deviceName = (string) $activity->productReferenceIdentifier?->displayValue;
        $this->programId = (string) $activity->programUuid();
        $this->quantity = null;
        $this->quantityCode = $this->unitOf($activity);
        $this->reasonReference = $activity->reasonReferences
            ->map(static fn(Identifier $identifier): array => [
                'uuid' => $identifier->value,
                'type' => ServiceRequestDraftFormData::resourceType($identifier) ?: ResourceType::CONDITION->value,
            ])
            ->filter(static fn(array $reason): bool => in_array($reason['type'], self::REASON_TYPES, true))
            ->values()
            ->all();
        $this->reset('parameterValues', 'parameter');

        ['start' => $start, 'end' => $end] = $this->scheduleOf($activity);
        $this->fillPeriod($start, $end);
        $this->fitPeriodIntoProgram();
    }

    /**
     * Fill the period with the shortest wait and the default length.
     *
     * @return void
     */
    public function fillDefaultPeriod(): void
    {
        $this->fillPeriod(null, null);
    }

    /**
     * Shorten the period to the longest one the medical program allows.
     *
     * @return void
     */
    public function fitPeriodIntoProgram(): void
    {
        $maxDays = $this->programSetting('request_max_period_day');
        $start = $this->dateOf($this->startedAt);

        if ($maxDays !== null && $start !== null && $this->periodDays() > (int) $maxDays) {
            $this->endedAt = $start->addDays((int) $maxDays)->format(config('app.date_format'));
        }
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
     * Ways to request a device the medical program allows.
     *
     * @return list<string>
     */
    public function codeTypes(): array
    {
        return $this->programSetting('device_request_allowed_code_types') ?: array_column(CodeType::cases(), 'value');
    }

    /**
     * Types of devices that can be requested. Assistive devices are requested only without a medical program.
     *
     * @return array<string, array{system: string, code: string, label: string}>
     */
    public function deviceTypes(): array
    {
        $assistive = $this->typesOf(self::ASSISTIVE_TYPES);

        return $this->programId === '' ? $assistive : array_diff_key($this->typesOf(self::PROGRAM_TYPES), $assistive);
    }

    /**
     * Units a quantity of devices is counted in by their codes.
     *
     * @return array<int|string, string>
     */
    public function quantityUnits(): array
    {
        return $this->labels($this->quantitySystem);
    }

    /**
     * Units the parameters of a device are measured in by their codes.
     *
     * @return array<int|string, string>
     */
    public function measurementUnits(): array
    {
        return $this->labels(Parameter::UNIT_SYSTEM);
    }

    /**
     * Forget the medical record once the type of the reason is changed.
     *
     * @param  mixed  $value
     * @param  string|null  $key  Index of the reason and the name of its field
     * @return void
     */
    public function updatedReasonReference(mixed $value, ?string $key = null): void
    {
        if (str_ends_with((string) $key, '.type')) {
            $this->reasonReference[(int) $key]['uuid'] = '';
        }
    }

    /**
     * Whether a device of the types can be requested.
     *
     * @param  list<array{system: string, code: string}>  $types
     * @return bool
     */
    public function isPermitted(array $types): bool
    {
        $keys = array_map(static fn(array $type): string => $type['system'] . '|' . $type['code'], $types);
        $isAssistive = array_intersect_key($this->typesOf(self::ASSISTIVE_TYPES), array_flip($keys)) !== [];

        return $this->programId === ''
            ? $isAssistive
            : !$isAssistive && array_intersect_key($this->typesOf(self::PROGRAM_TYPES), array_flip($keys)) !== [];
    }

    /**
     * Parameters a device of the types is described by: the configured ones and all the others as optional.
     * The type of a value is a string unless it is configured.
     *
     * @param  list<array{system: string, code: string}>  $types
     * @return array<string, array{system: string, code: string, label: string, isRequired: bool, allowed: list<string>|null, type: string, dictionary: string|null, options: array<int|string, string>}>
     */
    public function parameterDefinitions(array $types): array
    {
        $definitions = dictionary()->deviceConfigurations()->parametersFor($types);
        $labels = $this->labels(self::PARAMETER_SYSTEM);

        foreach (array_keys($labels) as $code) {
            $definitions[self::PARAMETER_SYSTEM . '|' . $code] ??= [
                'system' => self::PARAMETER_SYSTEM, 'code' => (string) $code, 'isRequired' => false, 'allowed' => null,
            ];
        }

        $configurations = dictionary()->deviceParameterConfigurations();

        return array_map(function (array $definition) use ($configurations, $labels): array {
            $settings = array_merge(...$configurations->settingsForCode($definition['system'], $definition['code']));
            $dictionary = data_get($settings, 'DEVICE_PARAMETER_DICTIONARY.check');
            $options = $dictionary === null ? [] : $this->labels($dictionary);

            return [
                ...$definition,
                'label' => $labels[$definition['code']] ?? $definition['code'],
                'type' => data_get($settings, 'DEVICE_PARAMETER_DATA_TYPE.check', 'string'),
                'dictionary' => $dictionary,
                'options' => $definition['allowed'] === null
                    ? $options
                    : array_intersect_key($options, array_flip($definition['allowed'])),
            ];
        }, $definitions);
    }

    /**
     * Quantities the device can be requested in under the medical program: whole packages within the limits.
     *
     * @param  array{packages: list<array{count: int, unit: string, maxDailyCount: float|null}>}|null  $device
     * @param  float|null  $remainingQuantity
     * @return list<int>
     */
    public function quantityOptions(?array $device, ?float $remainingQuantity): array
    {
        $options = [];

        foreach ($this->programId === '' ? [] : ($device['packages'] ?? []) as $package) {
            if ($package['unit'] !== $this->quantityCode) {
                continue;
            }

            $limits = array_filter([
                $remainingQuantity,
                $this->quantityLimit($this->programSetting('max_daily_count')),
                $this->quantityLimit($package['maxDailyCount']),
                (float) $package['count'] * self::QUANTITY_OPTIONS_LIMIT,
            ], static fn(?float $limit): bool => $limit !== null);

            for ($quantity = $package['count']; $quantity <= min($limits); $quantity += $package['count']) {
                $options[$quantity] = $quantity;
            }
        }

        ksort($options);

        return array_slice(array_values($options), 0, self::QUANTITY_OPTIONS_LIMIT);
    }

    /**
     * Rules the form has to meet to be stored as a draft.
     *
     * @param  list<string>  $programIds  Medical programs the user can request devices under
     * @param  array  $definitions  See parameterDefinitions()
     * @param  list<int>  $quantityOptions
     * @param  float|null  $remainingQuantity
     * @param  array<string, array<string, string>>  $reasons  Names of the records of the patient by their types and UUIDs
     * @param  string  $phone  Phone number the patient is informed by, empty when there is none
     * @return array
     */
    public function rulesForStoring(
        array $programIds,
        array $definitions,
        array $quantityOptions,
        ?float $remainingQuantity,
        array $reasons,
        string $phone,
    ): array {
        $rules = $this->rulesForSubmission();

        $rules['programId'][] = Rule::in($programIds);
        $rules['codeType'] = ['required', Rule::in($this->codeTypes())];
        $rules['quantityCode'] = ['nullable', 'required_with:quantity', Rule::in(array_map(strval(...), array_keys($this->quantityUnits())))];
        $rules['quantity'] = [
            ...$rules['quantity'],
            ...($remainingQuantity === null ? [] : ['lte:' . $remainingQuantity]),
            ...($this->programId === '' ? [] : [Rule::in($quantityOptions)]),
        ];
        $rules['confirmedPhone'] = $phone === '' ? ['nullable', 'string'] : ['required', Rule::in([$phone])];

        foreach ($this->reasonReference as $index => $reason) {
            $rules['reasonReference.' . $index . '.uuid'] = [
                Rule::in(array_keys($reasons[$reason['type']] ?? [])),
            ];
        }

        foreach ($definitions as $key => $definition) {
            $rules = [...$rules, ...$this->rulesForParameter('parameterValues.' . $key, $definition)];
        }

        return $rules;
    }

    /**
     * Rules a device request based on the activity adds to the ones for storing: the device, the program and the unit
     * have to be the ones of the activity, and the period has to be within the ones of the activity and its care plan.
     *
     * @param  CarePlanActivity  $activity
     * @return array
     */
    public function rulesForActivity(CarePlanActivity $activity): array
    {
        $device = $this->deviceOf($activity);
        $programId = (string) $activity->programUuid();
        $isLimited = $activity->plannedQuantity() !== null;
        $schedule = $this->scheduleOf($activity);
        $planPeriod = $this->periodOf($activity->carePlan);
        $period = $this->periodRules();

        return [
            'codeType' => ['required', Rule::in([$device['codeType']])],
            'deviceSystem' => $device['deviceSystem'] === '' ? ['nullable'] : ['required', Rule::in([$device['deviceSystem']])],
            'deviceId' => ['required', Rule::in([$device['deviceId']])],
            'programId' => $programId === '' ? ['prohibited'] : ['required', Rule::in([$programId])],
            ...($isLimited ? ['quantityCode' => ['required', Rule::in([$this->unitOf($activity)])]] : []),
            'startedAt' => [...$period['startedAt'], $this->withinPeriod('startTime', $schedule), $this->withinPeriod('startTime', $planPeriod)],
            'endedAt' => [...$period['endedAt'], $this->withinPeriod('endTime', $schedule), $this->withinPeriod('endTime', $planPeriod)],
        ];
    }

    /**
     * Rules a stored draft has to meet before it is sent to eHealth.
     *
     * @return array
     */
    public function rulesForSubmission(): array
    {
        return [
            ...$this->contextRules(),
            'intent' => ['required', 'in:order'],
            'priority' => ['required', 'in:routine'],
            'codeType' => ['required', Rule::enum(CodeType::class)],
            'deviceSystem' => ['nullable', 'required_if:codeType,' . CodeType::CLASSIFICATION_TYPE->value, 'string'],
            'deviceId' => ['required', 'string'],
            'quantity' => [$this->isQuantityRequired() ? 'required' : 'nullable', 'integer', 'min:1'],
            'quantityCode' => ['nullable', 'required_with:quantity', 'string'],
            ...$this->programRules(),
            ...$this->periodRules(),
            'reasonReference' => ['array'],
            'reasonReference.*.type' => ['required', Rule::in(self::REASON_TYPES)],
            'reasonReference.*.uuid' => ['required', 'uuid', 'distinct'],
            'parameter' => ['array'],
            'note' => ['nullable', 'string'],
            'informWith' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Validate the form against the given rules along with the device, and fill its parameters.
     *
     * @param  array  $rules
     * @param  array{types: list<array{system: string, code: string}>, properties: list<array<string, mixed>>}  $device
     * @param  array  $definitions  See parameterDefinitions()
     * @return array
     */
    public function validateWithDevice(array $rules, array $device, array $definitions): array
    {
        return $this
            ->withValidator(fn(Validator $validator) => $validator
                ->after($this->validatePeriod(...))
                ->after($this->validateProgramPeriod(...))
                ->after(fn(Validator $validator) => $this->validateType($validator, $device['types']))
                ->after(fn(Validator $validator) => $this->validateParameters($validator, $definitions, $device['properties'])))
            ->validate($rules);
    }

    /**
     * Rules of the entered value of the parameter.
     *
     * @param  string  $field
     * @param  array{type: string, isRequired: bool, allowed: list<string>|null, options: array<int|string, string>}  $definition
     * @return array<string, array>
     */
    protected function rulesForParameter(string $field, array $definition): array
    {
        $presence = $definition['isRequired'] ? 'required' : 'nullable';
        $allowed = $definition['allowed'];

        if ($allowed === []) {
            return [$field => [$presence, $this->refusal('parameter_no_common_value')]];
        }

        return match ($definition['type']) {
            'boolean' => [$field => [$presence, Rule::in($allowed === null
                ? ['0', '1']
                : array_map(static fn(string $value): string => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0', $allowed))]],
            'codeable_concept' => [$field => [$presence, Rule::in(array_map(strval(...), array_keys($definition['options'])))]],
            'string' => [$field => [$presence, 'string', ...($allowed === null ? [] : [Rule::in($allowed)])]],
            'quantity' => $this->rulesForMeasurement($field, $definition['isRequired'], [$field . '.code'], [$field . '.value'], $allowed),
            'range' => [
                ...$this->rulesForMeasurement(
                    $field . '.low',
                    $definition['isRequired'],
                    [$field . '.low.code', $field . '.high.value', $field . '.high.code'],
                    [$field . '.low.value', $field . '.high.value', $field . '.high.code'],
                ),
                ...array_merge_recursive(
                    $this->rulesForMeasurement(
                        $field . '.high',
                        $definition['isRequired'],
                        [$field . '.low.value', $field . '.low.code', $field . '.high.code'],
                        [$field . '.low.value', $field . '.low.code', $field . '.high.value'],
                    ),
                    [$field . '.high.value' => ['gte:' . $field . '.low.value'], $field . '.high.code' => ['same:' . $field . '.low.code']],
                ),
            ],
            default => [$field => [$presence, $this->refusal('parameter_type')]],
        };
    }

    /**
     * Rules of a measured value and its unit, which are entered together.
     *
     * @param  string  $field
     * @param  bool  $isRequired
     * @param  list<string>  $withValue  Fields the value is required with
     * @param  list<string>  $withCode  Fields the unit is required with
     * @param  list<string>|null  $allowed
     * @return array<string, array>
     */
    protected function rulesForMeasurement(string $field, bool $isRequired, array $withValue, array $withCode, ?array $allowed = null): array
    {
        return [
            $field . '.value' => [
                'nullable',
                $isRequired ? 'required' : 'required_with:' . implode(',', $withValue),
                'numeric',
                ...($allowed === null ? [] : [Rule::in($allowed)]),
            ],
            $field . '.code' => ['nullable', $isRequired ? 'required' : 'required_with:' . implode(',', $withCode), 'string'],
        ];
    }

    /**
     * Rule refusing any value with the message.
     *
     * @param  string  $message
     * @return Closure
     */
    protected function refusal(string $message): Closure
    {
        return static fn(string $attribute, mixed $value, Closure $fail) => $fail(__('device-requests.validation.' . $message));
    }

    /**
     * Rule keeping the date with the time of the given field within the period.
     *
     * @param  string  $timeField
     * @param  array{start: CarbonImmutable|null, end: CarbonImmutable|null}  $period
     * @return Closure
     */
    protected function withinPeriod(string $timeField, array $period): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($timeField, $period): void {
            $moment = $this->dateOf((string) $value)?->setTimeFromTimeString($this->{$timeField} ?: '00:00');

            if ($moment === null
                || $period['start']?->startOfMinute()->greaterThan($moment)
                || $period['end']?->lessThan($moment)) {
                $fail(__('device-requests.validation.activity_period_limit'));
            }
        };
    }

    /**
     * Check that the period is not longer than the medical program allows.
     *
     * @param  Validator  $validator
     * @return void
     */
    protected function validateProgramPeriod(Validator $validator): void
    {
        $maxDays = $this->programSetting('request_max_period_day');

        if ($maxDays !== null && !$validator->errors()->hasAny(['startedAt', 'endedAt']) && $this->periodDays() > (int) $maxDays) {
            $validator->errors()->add('endedAt', __('device-requests.validation.program_period_limit'));
        }
    }

    /**
     * Check that a device of the types can be requested.
     *
     * @param  Validator  $validator
     * @param  list<array{system: string, code: string}>  $types
     * @return void
     */
    protected function validateType(Validator $validator, array $types): void
    {
        if (!$validator->errors()->hasAny(['deviceId', 'programId']) && !$this->isPermitted($types)) {
            $validator->errors()->add('deviceId', $this->programId === ''
                ? __('device-requests.validation.assistive_only_without_program')
                : __('device-requests.validation.type_not_prescribable'));
        }
    }

    /**
     * Fill the parameters from the entered values. A model of the device has to have the properties it is requested with.
     *
     * @param  Validator  $validator
     * @param  array  $definitions
     * @param  list<array<string, mixed>>  $properties
     * @return void
     */
    protected function validateParameters(Validator $validator, array $definitions, array $properties): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $this->parameter = [];

        foreach ($definitions as $key => $definition) {
            $value = $this->parameterValues[$key] ?? '';
            $ofParameter = array_values(array_filter(
                $properties,
                static fn(array $property): bool => $property['type']['system'] . '|' . $property['type']['code'] === $key,
            ));

            if ($this->isBlank($value)) {
                if (count($ofParameter) > 1) {
                    $validator->errors()->add('parameterValues.' . $key, __('device-requests.validation.model_property_required'));
                }

                continue;
            }

            $parameter = Parameter::map($definition, $value);
            $parameter = $ofParameter === [] ? $parameter : Parameter::fromProperty($parameter, $ofParameter);

            if ($parameter === null) {
                $validator->errors()->add('parameterValues.' . $key, __('errors.ehealth.messages.device_parameter_property_mismatch'));
            } else {
                $this->parameter[] = $parameter;
            }
        }
    }

    /**
     * Whether nothing is entered.
     *
     * @param  mixed  $value
     * @return bool
     */
    protected function isBlank(mixed $value): bool
    {
        return is_array($value) ? array_all($value, $this->isBlank(...)) : blank($value);
    }

    /**
     * Whether the quantity has to be given: under a medical program and for an activity with a planned quantity,
     * which sets the unit.
     *
     * @return bool
     */
    protected function isQuantityRequired(): bool
    {
        return $this->programId !== '' || ($this->basedOn !== [] && $this->quantityCode !== '');
    }

    /**
     * Device the activity requests as the values of the form.
     *
     * @param  CarePlanActivity  $activity
     * @return array{codeType: string, deviceSystem: string, deviceId: string}
     */
    protected function deviceOf(CarePlanActivity $activity): array
    {
        $type = $activity->productConcept?->coding->first();

        return [
            'codeType' => ($type === null ? CodeType::DEVICE_DEFINITION : CodeType::CLASSIFICATION_TYPE)->value,
            'deviceSystem' => (string) $type?->system,
            'deviceId' => (string) ($type === null ? $activity->productUuid() : $type->code),
        ];
    }

    /**
     * Unit the quantity of the activity is counted in, empty when the activity sets no quantity.
     *
     * @param  CarePlanActivity  $activity
     * @return string
     */
    protected function unitOf(CarePlanActivity $activity): string
    {
        return $activity->plannedQuantity() === null
            ? ''
            : strtolower((string) ($activity->quantityQuantity?->code ?? $activity->quantityCode));
    }

    /**
     * Scheduled period of the activity in the application timezone.
     *
     * @param  CarePlanActivity  $activity
     * @return array{start: CarbonImmutable|null, end: CarbonImmutable|null}
     */
    protected function scheduleOf(CarePlanActivity $activity): array
    {
        $period = data_get(Repository::carePlanActivity()->getResource($activity), 'detail.scheduledPeriod') ?? [];

        return array_map(
            static fn(?string $moment): ?CarbonImmutable => $moment === null
                ? null
                : CarbonImmutable::parse($moment)->setTimezone(config('app.timezone')),
            ['start' => $period['start'] ?? null, 'end' => $period['end'] ?? null],
        );
    }

    /**
     * Setting of the chosen medical program, null when it has none.
     *
     * @param  string  $name
     * @return mixed
     */
    protected function programSetting(string $name): mixed
    {
        return $this->programId === ''
            ? null
            : data_get(dictionary()->medicalPrograms()->firstWhere('id', $this->programId), 'medical_program_settings.' . $name);
    }

    /**
     * Types of devices the named configuration allows, keyed by the dictionary and the code.
     *
     * @param  string  $configuration
     * @return array<string, array{system: string, code: string, label: string}>
     */
    protected function typesOf(string $configuration): array
    {
        $types = [];

        foreach (dictionary()->dictionaryConfigurations()->allowedCodes($configuration) as $allowed) {
            foreach ($this->labels($allowed['system']) as $code => $label) {
                if (!isset($allowed['codes']) || in_array((string) $code, $allowed['codes'], true)) {
                    $types[$allowed['system'] . '|' . $code] = ['system' => $allowed['system'], 'code' => (string) $code, 'label' => $label];
                }
            }
        }

        return $types;
    }

    /**
     * Names of the values of the dictionary by their codes, empty when there is no such dictionary.
     *
     * @param  string  $name
     * @return array<int|string, string>
     */
    protected function labels(string $name): array
    {
        $dictionaries = dictionary()->basics();

        return $dictionaries->contains('name', $name) ? $dictionaries->byName($name)->flattenedChildValues()->all() : [];
    }

    /**
     * Highest quantity for the whole period with the given daily limit, null when there is no limit.
     *
     * @param  int|float|string|null  $dailyCount
     * @return float|null
     */
    protected function quantityLimit(int|float|string|null $dailyCount): ?float
    {
        return $dailyCount === null ? null : (float) $dailyCount * $this->periodDays();
    }

    /**
     * Number of days between the start and the end of the period.
     *
     * @return int
     */
    protected function periodDays(): int
    {
        $start = $this->dateOf($this->startedAt);
        $end = $this->dateOf($this->endedAt);

        return $start === null || $end === null ? 0 : max(0, (int) round($start->diffInDays($end)));
    }

    /**
     * Date in the format of the form at midnight, null when it is malformed.
     *
     * @param  string  $date
     * @return CarbonImmutable|null
     */
    protected function dateOf(string $date): ?CarbonImmutable
    {
        return CarbonImmutable::canBeCreatedFromFormat($date, config('app.date_format'))
            ? CarbonImmutable::createFromFormat('!' . config('app.date_format'), $date, config('app.timezone'))
            : null;
    }

    /**
     * Localized names of the fields for validation errors.
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'codeType' => __('device-requests.attributes.device_code_type'),
            'deviceId' => __('device-requests.attributes.device_id'),
            'programId' => __('device-requests.attributes.program_id'),
            'quantity' => __('device-requests.attributes.quantity'),
            'quantityCode' => __('device-requests.attributes.quantity_code'),
            'startedAt' => __('device-requests.attributes.started_at'),
            'endedAt' => __('device-requests.attributes.ended_at'),
            'startTime' => __('referrals.period_fields.start_time'),
            'endTime' => __('referrals.period_fields.end_time'),
            'informWith' => __('device-requests.attributes.inform_with'),
            'reasonReference.*.type' => __('device-requests.form.reason_type'),
            'reasonReference.*.uuid' => __('device-requests.form.reason_record'),
            'parameterValues.*' => __('device-requests.form.value'),
            'parameterValues.*.value' => __('device-requests.form.value'),
            'parameterValues.*.code' => __('device-requests.form.unit'),
            'parameterValues.*.low.value' => __('device-requests.form.minimum'),
            'parameterValues.*.low.code' => __('device-requests.form.unit'),
            'parameterValues.*.high.value' => __('device-requests.form.maximum'),
            'parameterValues.*.high.code' => __('device-requests.form.unit'),
            'knedp' => __('forms.knedp'),
            'keyContainer' => __('forms.key_container'),
            'password' => __('forms.password'),
        ];
    }

    /**
     * Messages of the rules that need an explanation.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'encounterUuid.required' => __('referrals.encounter_required'),
            'codeType.in' => __('device-requests.validation.selection_disallowed'),
            'deviceId.in' => __('device-requests.validation.activity_mismatch'),
            'deviceSystem.in' => __('device-requests.validation.activity_mismatch'),
            'programId.prohibited' => __('device-requests.validation.activity_mismatch'),
            'programId.required' => __('device-requests.validation.activity_mismatch'),
            'programId.in' => __('device-requests.validation.program_unavailable'),
            'programId.not_in' => __('device-requests.validation.care_plan_required'),
            'quantity.required' => $this->programId === ''
                ? __('device-requests.validation.activity_quantity_required')
                : __('device-requests.validation.program_quantity_required'),
            'quantity.lte' => __('device-requests.validation.quantity_limit'),
            'quantity.in' => __('device-requests.validation.quantity_packaging'),
            'quantityCode.in' => $this->basedOn === []
                ? __('device-requests.validation.quantity_unit_invalid')
                : __('errors.ehealth.messages.quantity_unit_activity_mismatch'),
            'confirmedPhone.required' => __('device-requests.validation.phone_confirmation_required'),
            'confirmedPhone.in' => __('device-requests.validation.phone_confirmation_required'),
            'reasonReference.*.uuid.in' => __('device-requests.validation.reason_unavailable'),
            'reasonReference.*.uuid.distinct' => __('device-requests.validation.reason_duplicate'),
            'parameterValues.*.in' => __('device-requests.validation.parameter_value_disallowed'),
            'parameterValues.*.value.in' => __('device-requests.validation.parameter_value_disallowed'),
            'requesterEmployeeUuid.required' => __('care-plan.referral_author_unavailable'),
            'requesterLegalEntityUuid.required' => __('care-plan.referral_author_unavailable'),
        ];
    }
}
