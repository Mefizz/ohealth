<?php

declare(strict_types=1);

namespace Tests\Feature\DeviceRequest;

use App\Classes\eHealth\Api\Configuration;
use App\Classes\eHealth\Api\DeviceDefinition;
use App\Classes\eHealth\Api\Patient\DeviceRequest;
use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestGetMany;
use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationGetMany;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsDeviceRequestResponses;
use Tests\TestCase;

class DeviceRequestApiTest extends TestCase
{
    use BuildsDeviceRequestResponses;

    protected const string PERSON = '22222222-2222-4222-8222-222222222222';

    protected const string ID = '11111111-1111-4111-8111-111111111111';

    protected const string URL = '/api/patients/' . self::PERSON . '/device_requests';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ehealth.api.domain', 'https://ehealth.invalid');
        Http::preventStrayRequests();
    }

    public function test_device_request_is_returned_with_its_values(): void
    {
        Http::fake(['*' => Http::response(['data' => $this->deviceRequestResource()])]);

        $details = $this->fakedDeviceApi(DeviceRequest::class)->getById(self::PERSON, self::ID)->validate();

        $this->assertInstanceOf(DeviceRequestDetails::class, $details);
        $this->assertSame(self::ID, $details->get('id'));
        $this->assertSame(50, data_get($details, 'remaining_quantity.value'));
        $this->assertSame(10, data_get($details, 'parameter.0.value_quantity.value'));
        $this->assertFalse(data_get($details, 'parameter.1.value_boolean'));
        Http::assertSent(static fn(Request $request): bool => parse_url($request->url(), PHP_URL_PATH) === self::URL . '/' . self::ID);
    }

    public function test_list_is_returned_as_a_collection(): void
    {
        Http::fake(['*' => Http::response(['data' => [$this->deviceRequestResource()]])]);

        $list = $this->fakedDeviceApi(DeviceRequest::class)->getBySearchParams(self::PERSON, ['status' => 'active'])->validate();

        $this->assertInstanceOf(DeviceRequestGetMany::class, $list);
        $this->assertInstanceOf(DeviceRequestDetails::class, $list->first());

        foreach (['authored_on', 'requester_legal_entity', 'encounter', 'dispense_valid_to', 'based_on'] as $field) {
            $this->assertEquals($this->deviceRequestResource()[$field], $list->first()->get($field));
        }

        Http::assertSent(static fn(Request $request): bool => $request['status'] === 'active');
    }

    public static function malformedFields(): array
    {
        return array_map(static fn(string $field): array => [$field], [
            'id', 'status', 'requisition', 'subject.identifier.value', 'requester_legal_entity', 'occurrence_period', 'code', 'quantity.code',
        ]);
    }

    #[DataProvider('malformedFields')]
    public function test_malformed_device_request_is_not_accepted(string $field): void
    {
        Http::fake(['*' => Http::response(['data' => Arr::except($this->deviceRequestResource(), $field)])]);

        $this->expectException(ValidationException::class);

        $this->fakedDeviceApi(DeviceRequest::class)->getById(self::PERSON, self::ID)->validate();
    }

    public static function submissions(): array
    {
        return [
            'create' => ['createSigned', [['signed_data' => 'signed']], 'POST', ''],
            'resend' => ['resendSms', [self::ID], 'PATCH', '/' . self::ID . '/actions/resend'],
            'revoke' => ['revoke', [self::ID, ['signed_data' => 'signed']], 'PATCH', '/' . self::ID . '/actions/revoke'],
            'mark in error' => ['markInError', [self::ID, ['signed_data' => 'signed']], 'PATCH', '/' . self::ID . '/actions/mark_in_error'],
            'complete' => ['complete', [self::ID], 'PATCH', '/' . self::ID . '/actions/complete'],
        ];
    }

    #[DataProvider('submissions')]
    public function test_submission_returns_the_job(string $method, array $arguments, string $verb, string $path): void
    {
        Http::fakeSequence()
            ->push(['data' => ['status' => 'pending', 'links' => [['entity' => 'job', 'href' => '/jobs/1']]]], 202)
            ->push(['data' => ['status' => 'pending']], 202);
        $api = $this->fakedDeviceApi(DeviceRequest::class);

        $this->assertSame('/jobs/1', $api->{$method}(self::PERSON, ...$arguments)->validate()['links'][0]['href']);
        Http::assertSent(static fn(Request $request): bool => $request->method() === $verb
            && parse_url($request->url(), PHP_URL_PATH) === self::URL . $path);
        $this->expectException(ValidationException::class);
        $api->{$method}(self::PERSON, ...$arguments)->validate();
    }

    public function test_prequalification_returns_the_checked_programs(): void
    {
        Http::fake(['*' => Http::response(['data' => [
            ['program_id' => self::ID, 'program_name' => 'Тест-смужки', 'status' => 'INVALID', 'rejection_reason' => 'Відмова'],
        ]])]);

        $programs = $this->fakedDeviceApi(DeviceRequest::class)->prequalify(self::PERSON, [])->validate();

        $this->assertInstanceOf(ProgramQualificationGetMany::class, $programs);
        $this->assertSame('Відмова', $programs->first()->get('rejection_reason'));
    }

    public function test_model_of_a_device_keeps_its_catalogue_data(): void
    {
        Http::fakeSequence()
            ->push(['data' => $this->deviceDefinitionResource()])
            ->push(['data' => [Arr::except($this->deviceDefinitionResource(), 'classification_types')]]);
        $api = $this->fakedDeviceApi(DeviceDefinition::class);

        $model = $api->getById('55555555-5555-4555-8555-555555555555')->validate();

        $this->assertInstanceOf(DeviceDefinitionDetails::class, $model);
        $this->assertSame(50, data_get($model, 'packaging.packaging_count'));
        $this->assertTrue(data_get($model, 'program_devices.0.device_request_allowed'));
        $this->assertSame(10, data_get($model, 'properties.0.value_integer'));
        $this->expectException(ValidationException::class);
        $api->getMany()->validate();
    }

    public function test_settings_of_a_configuration_are_decoded(): void
    {
        $configuration = ['id' => self::ID, 'name' => 'assistive_devices', 'is_active' => true];
        Http::fakeSequence()
            ->push(['data' => [[...$configuration, 'settings' => '[{"codes":["18_03_06"],"system":"eHealth/assistive_devices"}]']]])
            ->push(['data' => [[...$configuration, 'settings' => 'not json']]]);
        $api = $this->fakedDeviceApi(Configuration::class);

        $settings = $api->getDictionaries()->validate()->first()->get('settings');

        $this->assertSame([['codes' => ['18_03_06'], 'system' => 'eHealth/assistive_devices']], $settings);
        $this->expectException(ValidationException::class);
        $api->getDictionaries()->validate();
    }
}
