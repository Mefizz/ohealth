<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\DeviceConfigurationDictionary;
use App\Services\Dictionary\Dictionaries\DeviceParameterConfigurationDictionary;
use App\Services\Dictionary\Dictionaries\DictionaryConfigurationDictionary;
use App\Services\Dictionary\Dictionaries\MedicalProgramDictionary;
use App\Services\Dictionary\DictionaryManager;
use Illuminate\Support\Facades\Cache;

/**
 * Dictionaries and configurations a device request depends on.
 */
trait CachesDeviceDictionaries
{
    protected const string PROGRAM = '66666666-6666-4666-8666-666666666666';

    protected const string PLAN_PROGRAM = '66666666-6666-4666-8666-666666666667';

    protected const string SYSTEM = 'device_definition_classification_type';

    protected const string STRIPS = self::SYSTEM . '|30221';

    protected const string WHEELCHAIR = self::SYSTEM . '|31127';

    protected const string PARAMETER = 'device_request_code_parameter|';

    /**
     * Test strips are requested under a program, wheelchairs without it and with the brakes described.
     */
    protected function cacheDeviceDictionaries(): void
    {
        $dictionaries = [
            self::SYSTEM => ['30221' => 'Тест-смужки', '31127' => 'Крісло колісне'],
            'device_unit' => ['piece' => 'штука', 'pair' => 'пара'],
            'device_request_code_parameter' => ['width' => 'Ширина', 'brakes' => 'Гальма'],
            'eHealth/ucum/units' => ['cm' => 'см'],
        ];
        $settings = ['device_request_allowed_code_types' => ['CLASSIFICATION_TYPE', 'DEVICE_DEFINITION'], 'request_max_period_day' => 60];

        $this->cacheDictionary(BasicDictionary::KEY, [
            ...Cache::get(BasicDictionary::KEY, []),
            ...array_map(static fn(string $name, array $values): array => [
                'name' => $name,
                'values' => array_map(
                    static fn(int|string $code, string $description): array => ['code' => (string) $code, 'description' => $description, 'is_active' => true],
                    array_keys($values),
                    $values,
                ),
            ], array_keys($dictionaries), $dictionaries),
        ]);
        $this->cacheDictionary(MedicalProgramDictionary::KEY, [
            ['id' => self::PROGRAM, 'name' => 'Тест-смужки', 'type' => 'DEVICE', 'is_active' => true, 'device_request_allowed' => true, 'medical_program_settings' => $settings],
            [
                'id' => self::PLAN_PROGRAM, 'name' => 'За планом', 'type' => 'DEVICE', 'is_active' => true, 'device_request_allowed' => true,
                'medical_program_settings' => [...$settings, 'care_plan_required' => true],
            ],
        ]);
        $this->cacheDictionary(DictionaryConfigurationDictionary::KEY, [
            ['name' => 'prescribable_device_codes', 'settings' => json_encode([['system' => self::SYSTEM]])],
            ['name' => 'assistive_devices', 'settings' => json_encode([['system' => self::SYSTEM, 'codes' => ['31127']]])],
        ]);
        $this->cacheDictionary(DeviceConfigurationDictionary::KEY, [[
            'system' => self::SYSTEM, 'code' => '31127', 'settings' => json_encode([
                'DEVICE_REQUIRED_PARAMETERS' => [['check' => [['system' => 'device_request_code_parameter', 'code' => 'brakes']]]],
            ]),
        ]]);
        $this->cacheDictionary(DeviceParameterConfigurationDictionary::KEY, array_map(
            static fn(string $code, string $type): array => [
                'system' => 'device_request_code_parameter', 'code' => $code,
                'settings' => json_encode(['DEVICE_PARAMETER_DATA_TYPE' => ['check' => $type]]),
            ],
            ['width', 'brakes'],
            ['quantity', 'boolean'],
        ));
        $this->app->forgetInstance(DictionaryManager::class);
    }

    protected function cacheDictionary(string $key, array $rows): void
    {
        Cache::forever($key, $rows);
        Cache::forever($key . ':fresh', true);
    }
}
