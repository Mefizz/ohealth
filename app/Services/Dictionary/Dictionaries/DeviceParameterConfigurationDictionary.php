<?php

declare(strict_types=1);

namespace App\Services\Dictionary\Dictionaries;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\EHealthResponse;
use App\Services\Dictionary\DictionaryInterface;
use App\Services\Dictionary\RequiresAuthentication;

/**
 * Active configurations of the parameters of medical devices: the data type and the dictionary of a value.
 */
class DeviceParameterConfigurationDictionary implements DictionaryInterface, RequiresAuthentication
{
    /**
     * Dictionary unique identifier key.
     */
    public const string KEY = 'dictionaries.device_parameter_configuration';

    /**
     * Get the dictionary key.
     *
     * @return string Dictionary identifier for caching and registry
     */
    public function getKey(): string
    {
        return self::KEY;
    }

    /**
     * @inheritDoc
     */
    public function fetch(int $page = 1): EHealthResponse
    {
        return EHealth::configuration()->getDeviceParameters([
            'is_active' => 'true',
            'page' => $page,
            'page_size' => config('ehealth.api.page_size_max'),
        ]);
    }
}
