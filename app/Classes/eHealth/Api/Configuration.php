<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Responses\Collections\ConfigurationGetMany;
use App\Classes\eHealth\EHealthRequest as Request;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class Configuration extends Request
{
    protected const string URL_METADATA = '/api/configurations/metadata';
    protected const string URL_COMPOSITIONS = '/api/composition_configurations';
    protected const string URL_DEVICES = '/api/devices_configurations';
    protected const string URL_DEVICE_PARAMETERS = '/api/device_parameters_configurations';
    protected const string URL_DICTIONARIES = '/api/dictionaries_configurations';
    protected const string URL_OBSERVATIONS = '/api/observation_configurations';

    /**
     * Used to get the last updated_at (the latest updated_at date of any configuration within a single array of configurations dates)
     *
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/configurations/get-configurations-metadata
     */
    public function getMetadata(array $query = []): PromiseInterface|EHealthResponse
    {
        return $this->get(self::URL_METADATA, $query);
    }

    /**
     * Get configurations for compositions.
     *
     * @param  array{
     *     type?: string,
     *     category?: string,
     *     is_active?: bool,
     *     inserted_at_from?: string,
     *     inserted_at_to?: string,
     *     updated_at_from?: string,
     *     updated_at_to?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/configurations/get-composition-configurations-by-search-params
     */
    public function getCompositions(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();

        return $this->get(self::URL_COMPOSITIONS, $query);
    }

    /**
     * Get configurations for devices.
     *
     * @param  array{
     *     code?: string,
     *     system?: string,
     *     is_active?: bool,
     *     inserted_at_from?: string,
     *     inserted_at_to?: string,
     *     updated_at_from?: string,
     *     updated_at_to?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/configurations/get-devices-configurations-by-search-params
     */
    public function getDevices(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL_DEVICES, $this->normalizeActiveFilter($query));
    }

    /**
     * Get configurations for devices parameters.
     *
     * @param  array{
     *     code?: string,
     *     system?: string,
     *     is_active?: bool,
     *     inserted_at_from?: string,
     *     inserted_at_to?: string,
     *     updated_at_from?: string,
     *     updated_at_to?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/configurations/get-devices-configurations-by-search-params
     */
    public function getDeviceParameters(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL_DEVICE_PARAMETERS, $this->normalizeActiveFilter($query));
    }

    /**
     * Get configurations for dictionaries.
     *
     * @param  array{
     *     name?: string,
     *     is_active?: bool,
     *     inserted_at_from?: string,
     *     inserted_at_to?: string,
     *     updated_at_from?: string,
     *     updated_at_to?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/configurations/get-devices-configurations-by-search-params
     */
    public function getDictionaries(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL_DICTIONARIES, $this->normalizeActiveFilter($query));
    }

    /**
     * Get configurations for observations.
     *
     * @param  array{
     *     code?: string,
     *     system?: string,
     *     is_active?: bool,
     *     inserted_at_from?: string,
     *     inserted_at_to?: string,
     *     updated_at_from?: string,
     *     updated_at_to?: string,
     *     page?: int,
     *     page_size?: int
     * }  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/configurations/get-devices-configurations-by-search-params
     */
    public function getObservations(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();

        return $this->get(self::URL_OBSERVATIONS, $query);
    }

    /**
     * Validate the list of configurations of devices, of their parameters or of dictionaries. eHealth returns
     * the settings as a JSON string.
     *
     * @param  EHealthResponse  $response
     * @return ConfigurationGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): ConfigurationGetMany
    {
        $validator = Validator::make(['configurations' => $response->getData()], [
            'configurations' => ['present', 'array', 'list'],
            'configurations.*.id' => ['required', 'uuid'],
            'configurations.*.name' => ['required_without:configurations.*.code', 'string'],
            'configurations.*.code' => ['required_without:configurations.*.name', 'string'],
            'configurations.*.system' => ['required_with:configurations.*.code', 'string'],
            'configurations.*.is_active' => ['required', 'boolean'],
            'configurations.*.settings' => ['required', 'json'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Configuration validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return new ConfigurationGetMany(array_map(
            static fn(array $configuration): array => [
                ...$configuration,
                'settings' => json_decode($configuration['settings'], true, flags: JSON_THROW_ON_ERROR),
            ],
            $validator->validate()['configurations'],
        ));
    }
}
