<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Classes\eHealth\Api\Patient\DeviceRequest;
use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;

/**
 * Device requests, models of devices and configurations as eHealth returns them.
 */
trait BuildsDeviceRequestResponses
{
    /**
     * Device request with the fields eHealth documents.
     *
     * @return array<string, mixed>
     */
    protected function deviceRequestResource(array $attributes = []): array
    {
        return array_replace([
            'id' => '11111111-1111-4111-8111-111111111111',
            'status' => 'active',
            'intent' => 'order',
            'requisition' => 'AAAA-1111-BBBB-2222',
            'authored_on' => '2026-11-05T10:00:00Z',
            'occurrence_period' => ['start' => '2026-11-05T10:00:00Z', 'end' => '2026-12-05T10:00:00Z'],
            'dispense_valid_to' => '2026-12-05',
            'code' => ['coding' => [['system' => 'device_definition_classification_type', 'code' => '30221']]],
            'quantity' => ['value' => 100, 'system' => 'device_unit', 'code' => 'piece'],
            'remaining_quantity' => ['value' => 50, 'system' => 'device_unit', 'code' => 'piece', 'unit' => 'шт'],
            'encounter' => $this->deviceReference('encounter', '99999999-9999-4999-8999-999999999999'),
            'subject' => $this->deviceReference('patient', '22222222-2222-4222-8222-222222222222'),
            'requester' => $this->deviceReference('employee', '33333333-3333-4333-8333-333333333333'),
            'requester_legal_entity' => $this->deviceReference('legal_entity', '44444444-4444-4444-8444-444444444444'),
            'program' => $this->deviceReference('medical_program', '66666666-6666-4666-8666-666666666666'),
            'based_on' => [
                $this->deviceReference('care_plan', '77777777-7777-4777-8777-777777777777'),
                $this->deviceReference('activity', '88888888-8888-4888-8888-888888888888'),
            ],
            'parameter' => [
                ['code' => ['coding' => [['system' => 'device_request_code_parameter', 'code' => 'width']]], 'value_quantity' => ['value' => 10, 'system' => 'eHealth/ucum/units', 'code' => 'cm']],
                ['code' => ['coding' => [['system' => 'device_request_code_parameter', 'code' => 'presence_of_brakes']]], 'value_boolean' => false],
            ],
        ], $attributes);
    }

    /**
     * Model of a medical device in the program catalogue.
     *
     * @return array<string, mixed>
     */
    protected function deviceDefinitionResource(array $attributes = []): array
    {
        return array_replace([
            'id' => '55555555-5555-4555-8555-555555555555',
            'device_names' => [['name' => 'Тест-смужки', 'type' => 'user_friendly']],
            'classification_types' => [['system' => 'device_definition_classification_type', 'code' => '30221']],
            'packaging' => ['packaging_type' => 'box', 'packaging_count' => 50, 'packaging_unit' => 'piece'],
            'program_devices' => [[
                'id' => 'e477a845-972b-47a1-8ca3-1c71e4fd00c2', 'start_date' => '2026-01-01', 'end_date' => null,
                'device_request_allowed' => true, 'care_plan_activity_allowed' => true, 'max_daily_count' => 10,
            ]],
            'properties' => [['type' => ['system' => 'device_properties', 'code' => 'width'], 'value_integer' => 10]],
            'is_active' => true,
        ], $attributes);
    }

    /**
     * Reference to a record of eHealth.
     *
     * @return array<string, mixed>
     */
    protected function deviceReference(string $type, string $uuid): array
    {
        return ['identifier' => ['type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $type]]], 'value' => $uuid]];
    }

    /**
     * Response of eHealth validated as the client of device requests does it: a list of device requests or one of them.
     * The fields left out are filled with the documented ones.
     */
    protected function deviceRequestResponse(array $data, int $totalPages = 1): EHealthResponse
    {
        $complete = fn(array $record): array => $this->deviceRequestResource($record);
        $body = array_is_list($data)
            ? ['data' => array_map($complete, $data), 'paging' => ['page_number' => 1, 'total_pages' => $totalPages, 'total_entries' => count($data)]]
            : ['data' => $complete($data)];
        $method = array_is_list($data) ? 'validateMany' : 'validateResponse';

        return new EHealthResponse(
            new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR)),
            static fn(EHealthResponse $response): mixed => (fn(): mixed => $this->{$method}($response))
                ->call(new DeviceRequest(Http::getFacadeRoot())),
        );
    }

    /**
     * Client answered by the stubs of Http::fake().
     *
     * @template TApi of EHealthRequest
     *
     * @param  class-string<TApi>  $class
     * @return TApi
     */
    protected function fakedDeviceApi(string $class): EHealthRequest
    {
        $factory = Http::getFacadeRoot();
        $api = new $class($factory);
        $api->stub((fn() => $this->stubCallbacks)->call($factory));

        return $api;
    }
}
