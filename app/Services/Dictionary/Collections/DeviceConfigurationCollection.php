<?php

declare(strict_types=1);

namespace App\Services\Dictionary\Collections;

/**
 * Active eHealth configurations of the types of medical devices.
 */
class DeviceConfigurationCollection extends ConfigurationCollection
{
    /**
     * Parameters configured for the types of a device, keyed by the dictionary and the code of a parameter.
     * Only the values allowed by all the configurations are kept; null means that the values are not limited.
     *
     * @param  list<array{system: string, code: string}>  $types
     * @return array<string, array{system: string, code: string, isRequired: bool, allowed: list<string>|null}>
     */
    public function parametersFor(array $types): array
    {
        $parameters = [];

        foreach ($types as $type) {
            foreach ($this->settingsForCode($type['system'], $type['code']) as $settings) {
                foreach ($settings['DEVICE_REQUIRED_PARAMETERS'] ?? [] as $requirement) {
                    foreach ($requirement['check'] ?? [] as $parameter) {
                        $key = $parameter['system'] . '|' . $parameter['code'];
                        $parameters[$key] = [...$parameters[$key] ?? $this->parameter($parameter), 'isRequired' => true];
                    }
                }

                foreach ($settings['DEVICE_PARAMETER_ALLOWED_VALUES'] ?? [] as $limit) {
                    $key = $limit['condition']['system'] . '|' . $limit['condition']['code'];
                    $values = array_map(strval(...), $limit['check'] ?? []);
                    $parameters[$key] ??= $this->parameter($limit['condition']);
                    $parameters[$key]['allowed'] = $parameters[$key]['allowed'] === null
                        ? $values
                        : array_values(array_intersect($parameters[$key]['allowed'], $values));
                }
            }
        }

        return $parameters;
    }

    /**
     * Optional parameter with any value.
     *
     * @param  array{system: string, code: string}  $coding
     * @return array{system: string, code: string, isRequired: bool, allowed: null}
     */
    protected function parameter(array $coding): array
    {
        return ['system' => $coding['system'], 'code' => (string) $coding['code'], 'isRequired' => false, 'allowed' => null];
    }
}
