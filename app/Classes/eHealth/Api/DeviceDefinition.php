<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceDefinitionGetMany;
use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DeviceDefinition extends Request
{
    protected const string URL = '/api/v2/device_definitions';

    /**
     * Search all active device definitions in the system.
     *
     * @param  array{
     *     classification_type_system?: string,  // The system of Classification type that corresponds to dictionary name
     *     classification_type_code?: string, // The code of Classification type that corresponds to dictionary value
     *     model_number?: string,  // Model number for the device
     *     name?: string,  // Device name
     *     name_type?: string,  // Device name type. Dictionary device_name_type
     *     medical_program_id?: string,
     *     is_active?: bool,
     *     page?: int,
     *     page_size?: int
     * }  $filters
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://ehealthmisapi1.docs.apiary.io/#reference/public.-devices/get-device-definitions-v2/get-device-definitions-v2
     */
    public function getMany(array $filters = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters
        );

        return $this->get(self::URL, $mergedQuery);
    }

    /**
     * Get a single device definition by its UUID.
     *
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://ehealthmisapi1.docs.apiary.io/#reference/public.-devices/get-device-definitions-v2/get-device-definitions-v2
     */
    public function getById(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::URL . '/' . $id);
    }

    /**
     * Validate the device definition returned by its ID.
     *
     * @param  EHealthResponse  $response
     * @return DeviceDefinitionDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): DeviceDefinitionDetails
    {
        return new DeviceDefinitionDetails($this->validateDefinitions([$response->getData()])[0]);
    }

    /**
     * Validate the list of device definitions.
     *
     * @param  EHealthResponse  $response
     * @return DeviceDefinitionGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): DeviceDefinitionGetMany
    {
        return new DeviceDefinitionGetMany($this->validateDefinitions($response->getData()));
    }

    /**
     * Validate device definitions against the documented fields.
     *
     * @param  array  $definitions
     * @return array
     * @throws ValidationException
     */
    protected function validateDefinitions(array $definitions): array
    {
        $validator = Validator::make(['definitions' => $definitions], $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Device definition validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate()['definitions'];
    }

    /**
     * List of validation rules for device definitions. A property has one of the values described by its type.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return [
            'definitions' => ['present', 'array', 'list'],
            'definitions.*.id' => ['required', 'uuid'],
            'definitions.*.external_id' => ['nullable', 'string'],
            'definitions.*.is_active' => ['required', 'boolean'],
            'definitions.*.device_names' => ['required', 'array'],
            'definitions.*.device_names.*.name' => ['required', 'string'],
            'definitions.*.device_names.*.type' => ['required', 'string'],
            'definitions.*.classification_types' => ['required', 'array'],
            'definitions.*.classification_types.*.system' => ['required', 'string'],
            'definitions.*.classification_types.*.code' => ['required', 'string'],
            'definitions.*.description' => ['nullable', 'string'],
            'definitions.*.manufacturer' => ['nullable', 'array'],
            'definitions.*.manufacturer.name' => ['nullable', 'string'],
            'definitions.*.manufacturer.country' => ['nullable', 'string'],
            'definitions.*.model_number' => ['nullable', 'string'],
            'definitions.*.part_number' => ['nullable', 'string'],
            'definitions.*.note' => ['nullable', 'string'],
            'definitions.*.parent_id' => ['nullable', 'uuid'],
            'definitions.*.packaging' => ['nullable', 'array'],
            'definitions.*.packaging.packaging_type' => ['nullable', 'string'],
            'definitions.*.packaging.packaging_count' => ['required_with:definitions.*.packaging', 'numeric'],
            'definitions.*.packaging.packaging_unit' => ['required_with:definitions.*.packaging', 'string'],
            'definitions.*.program_devices' => ['nullable', 'array'],
            'definitions.*.program_devices.*.id' => ['required', 'uuid'],
            'definitions.*.program_devices.*.start_date' => ['nullable', 'date'],
            'definitions.*.program_devices.*.end_date' => ['nullable', 'date'],
            'definitions.*.program_devices.*.device_request_allowed' => ['nullable', 'boolean'],
            'definitions.*.program_devices.*.care_plan_activity_allowed' => ['nullable', 'boolean'],
            'definitions.*.program_devices.*.registry_number' => ['nullable', 'string'],
            'definitions.*.program_devices.*.max_daily_count' => ['nullable', 'numeric'],
            'definitions.*.properties' => ['nullable', 'array'],
            'definitions.*.properties.*.type.system' => ['required', 'string'],
            'definitions.*.properties.*.type.code' => ['required', 'string'],
            'definitions.*.properties.*.value_integer' => ['nullable', 'integer'],
            'definitions.*.properties.*.value_decimal' => ['nullable', 'numeric'],
            'definitions.*.properties.*.value_boolean' => ['nullable', 'boolean'],
            'definitions.*.properties.*.value_string' => ['nullable', 'string'],
            'definitions.*.properties.*.value_codeable_concept' => ['nullable', 'array'],
            'definitions.*.properties.*.value_quantity' => ['nullable', 'array'],
            'definitions.*.properties.*.value_range' => ['nullable', 'array'],
        ];
    }
}
