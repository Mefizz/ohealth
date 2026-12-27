<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Enums\DeviceRequest\CodeType;
use App\Livewire\DeviceRequestRequest\EncounterDeviceRequestRequestCreate;
use App\Livewire\DeviceRequestRequest\Forms\DeviceRequestDraftForm;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use App\Services\Dictionary\Dictionaries\DictionaryConfigurationDictionary;
use App\Services\Dictionary\DictionaryManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CachesDeviceDictionaries;
use Tests\TestCase;

class DeviceRequestDraftFormTest extends TestCase
{
    use CachesDeviceDictionaries;

    protected DeviceRequestDraftForm $form;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('uk');
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-05T12:00:00+02:00'));
        $this->cacheDeviceDictionaries();
        $this->form = new DeviceRequestDraftForm(new EncounterDeviceRequestRequestCreate(), 'form');
        $this->form->fill([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'patientUuid' => '22222222-2222-4222-8222-222222222222',
            'encounterUuid' => '99999999-9999-4999-8999-999999999999',
            'episodeUuid' => '99999999-9999-4999-8999-999999999998',
            'requesterEmployeeUuid' => '33333333-3333-4333-8333-333333333333',
            'requesterLegalEntityUuid' => '44444444-4444-4444-8444-444444444444',
            'deviceSystem' => self::SYSTEM,
            'deviceId' => '31127',
        ]);
        $this->form->fillDefaultPeriod();
    }

    public function test_parameters_keep_the_types_of_their_values(): void
    {
        $values = [
            'boolean' => '0',
            'string' => 'Опис',
            'codeable_concept' => 'small',
            'quantity' => ['value' => '12.5', 'code' => 'cm'],
            'range' => ['low' => ['value' => '12.5', 'code' => 'cm'], 'high' => ['value' => '20', 'code' => 'cm']],
        ];

        $this->validate(array_combine(array_map($this->key(...), array_keys($values)), $values), $this->definitions(array_keys($values)));

        $unit = ['code' => 'cm', 'system' => 'eHealth/ucum/units'];
        $this->assertSame([
            ['value_boolean' => false],
            ['value_string' => 'Опис'],
            ['value_codeable_concept' => ['coding' => [['system' => 'sizes', 'code' => 'small']]]],
            ['value_quantity' => ['value' => 12.5, ...$unit]],
            ['value_range' => ['low' => ['value' => 12.5, ...$unit], 'high' => ['value' => 20, ...$unit]]],
        ], array_map(static fn(array $parameter): array => array_diff_key($parameter, ['code' => true]), $this->form->parameter));
        $this->assertSame(
            [['system' => 'device_request_code_parameter', 'code' => 'boolean']],
            $this->form->parameter[0]['code']['coding'],
        );
    }

    #[DataProvider('invalidParameters')]
    public function test_invalid_parameter_is_reported_at_its_field(string $type, mixed $value, string $field, array $attributes = []): void
    {
        try {
            $this->validate([$this->key($type) => $value], $this->definitions([$type], $attributes));
            $this->fail('The parameter must be refused.');
        } catch (ValidationException $exception) {
            $key = 'form.parameterValues.' . $this->key($type) . $field;
            $this->assertArrayHasKey($key, $exception->errors());
            $this->assertStringNotContainsString('device_request_code_parameter', $exception->errors()[$key][0]);
        }
    }

    public static function invalidParameters(): array
    {
        $measured = static fn(string $value, string $code): array => ['value' => $value, 'code' => $code];

        return [
            'required one is empty' => ['boolean', '', '', ['isRequired' => true]],
            'required one is empty in every part' => ['quantity', $measured('', ''), '.value', ['isRequired' => true]],
            'value is not a number' => ['quantity', $measured('abc', 'cm'), '.value'],
            'value outside the dictionary' => ['codeable_concept', 'xl', ''],
            'value outside the configuration' => ['boolean', '1', '', ['allowed' => ['false']]],
            'no value is common for the configurations' => ['string', 'Опис', '', ['allowed' => []]],
            'unknown type' => ['date', '2026-11-05', ''],
            'bounds in different units' => ['range', ['low' => $measured('1', 'cm'), 'high' => $measured('20', 'kg')], '.high.code'],
            'maximum below the minimum' => ['range', ['low' => $measured('20', 'cm'), 'high' => $measured('1', 'cm')], '.high.value'],
        ];
    }

    public function test_empty_optional_parameter_is_left_out(): void
    {
        $this->validate([$this->key('quantity') => ['value' => '', 'code' => '']], $this->definitions(['quantity']));

        $this->assertSame([], $this->form->parameter);
    }

    #[DataProvider('modelProperties')]
    public function test_parameter_of_a_model_is_sent_as_the_model_has_it(string $value, ?int $expectedIndex): void
    {
        $property = static fn(float|int $number): array => [
            'type' => ['system' => 'device_request_code_parameter', 'code' => 'quantity'],
            'value_quantity' => ['value' => $number, 'code' => 'cm', 'system' => 'eHealth/ucum/units', 'unit' => 'см', 'comparator' => null],
        ];
        $properties = [$property(12.5), $property(20)];
        $this->form->codeType = CodeType::DEVICE_DEFINITION->value;

        if ($expectedIndex === null) {
            $this->expectException(ValidationException::class);
        }

        $this->validate(
            $value === '' ? [] : [$this->key('quantity') => ['value' => $value, 'code' => 'cm']],
            $this->definitions(['quantity']),
            $properties,
        );

        $this->assertEquals($properties[$expectedIndex]['value_quantity'], $this->form->parameter[0]['value_quantity']);
    }

    public static function modelProperties(): array
    {
        return ['not chosen' => ['', null], 'other value' => ['13', null], 'decimal' => ['12.5', 0], 'integer' => ['20.0', 1]];
    }

    public function test_quantities_are_whole_packages_within_the_limits(): void
    {
        $this->form->programId = self::PROGRAM;
        $this->form->quantityCode = 'piece';
        $this->form->endedAt = '15.11.2026';
        $packages = [
            ['count' => 30, 'unit' => 'piece', 'maxDailyCount' => 5.0],
            ['count' => 50, 'unit' => 'piece', 'maxDailyCount' => 10.0],
            ['count' => 10, 'unit' => 'pair', 'maxDailyCount' => null],
        ];

        $this->assertSame([30, 50, 100], $this->form->quantityOptions(['packages' => $packages], null));
        $this->assertSame([30, 50], $this->form->quantityOptions(['packages' => $packages], 60.0));
        $this->form->programId = '';
        $this->assertSame([], $this->form->quantityOptions(['packages' => $packages], null));
    }

    public function test_configured_parameters_are_required_and_the_others_are_optional(): void
    {
        $definitions = $this->form->parameterDefinitions([['system' => self::SYSTEM, 'code' => '31127']]);

        $this->assertTrue($definitions[$this->key('brakes')]['isRequired']);
        $this->assertSame('boolean', $definitions[$this->key('brakes')]['type']);
        $this->assertSame('Гальма', $definitions[$this->key('brakes')]['label']);
        $this->assertFalse($definitions[$this->key('width')]['isRequired']);
    }

    public function test_assistive_devices_are_separated_from_the_devices_of_programs(): void
    {
        $this->assertSame([self::WHEELCHAIR], array_keys($this->form->deviceTypes()));
        $this->form->programId = self::PROGRAM;
        $this->assertSame([self::STRIPS], array_keys($this->form->deviceTypes()));
        $this->assertSame('30221', $this->form->deviceTypes()[self::STRIPS]['code']);
    }

    public function test_nested_types_are_offered_without_the_inactive_ones(): void
    {
        $this->cacheDictionary(BasicDictionary::KEY, [['name' => 'eHealth/assistive_devices', 'values' => [
            ['code' => 'parent', 'description' => 'Категорія', 'is_active' => true, 'child_values' => [
                ['code' => 'branch', 'description' => 'Група', 'is_active' => true, 'child_values' => [
                    ['code' => '10101', 'description' => 'Виріб', 'is_active' => true],
                    ['code' => 'inactive-leaf', 'description' => 'Неактивний виріб', 'is_active' => false],
                ]],
            ]],
            ['code' => 'inactive-parent', 'description' => 'Неактивна категорія', 'is_active' => false, 'child_values' => [
                ['code' => 'hidden-leaf', 'description' => 'Прихований виріб', 'is_active' => true],
            ]],
        ]]]);
        $this->cacheDictionary(DictionaryConfigurationDictionary::KEY, [[
            'name' => 'assistive_devices',
            'settings' => [['system' => 'eHealth/assistive_devices', 'codes' => ['10101', 'inactive-leaf', 'hidden-leaf']]],
        ]]);
        $this->app->forgetInstance(DictionaryManager::class);

        $this->assertSame(
            ['eHealth/assistive_devices|10101' => ['system' => 'eHealth/assistive_devices', 'code' => '10101', 'label' => 'Виріб']],
            $this->form->deviceTypes(),
        );
    }

    protected function key(string $code): string
    {
        return self::PARAMETER . $code;
    }

    /**
     * Definitions of the parameters named after the types of their values.
     */
    protected function definitions(array $types, array $attributes = []): array
    {
        $definitions = array_map(static fn(string $type): array => [
            'system' => 'device_request_code_parameter', 'code' => $type, 'label' => $type, 'isRequired' => false, 'allowed' => null,
            'type' => $type, 'dictionary' => 'sizes', 'options' => ['small' => 'Малий'], ...$attributes,
        ], $types);

        return array_combine(array_map($this->key(...), $types), $definitions);
    }

    protected function validate(array $values, array $definitions, array $properties = []): void
    {
        $this->form->parameterValues = $values;
        $this->form->validateWithDevice(
            $this->form->rulesForStoring([self::PROGRAM], $definitions, [], null, [], ''),
            ['types' => [['system' => self::SYSTEM, 'code' => '31127']], 'properties' => $properties],
            $definitions,
        );
    }
}
