<?php

declare(strict_types=1);

namespace App\Services\Dictionary\Collections;

use Illuminate\Support\Collection;

/**
 * Active eHealth configurations. A configuration belongs either to a code of a dictionary or to a name.
 * eHealth returns the settings as a JSON string.
 */
class ConfigurationCollection extends Collection
{
    /**
     * Settings of the configurations of the dictionary code.
     *
     * @param  string  $system
     * @param  string  $code
     * @return list<array<string, mixed>>
     */
    public function settingsForCode(string $system, string $code): array
    {
        return $this->where('system', $system)->where('code', $code)->map($this->settings(...))->values()->all();
    }

    /**
     * Dictionary codes the named configuration allows. All codes of the dictionary are allowed when none are listed.
     *
     * @param  string  $name
     * @return list<array{system: string, codes?: list<string>}>
     */
    public function allowedCodes(string $name): array
    {
        return $this->where('name', $name)->flatMap($this->settings(...))->values()->all();
    }

    /**
     * Dictionary values the named configuration allows, keyed by the dictionary and the code.
     *
     * @param  string  $name
     * @param  BasicDictionaryCollection  $dictionaries
     * @return array<string, array{system: string, code: string, label: string}>
     */
    public function allowedValues(string $name, BasicDictionaryCollection $dictionaries): array
    {
        $values = [];

        foreach ($this->allowedCodes($name) as $allowed) {
            $labels = $dictionaries->contains('name', $allowed['system'])
                ? $dictionaries->byName($allowed['system'])->flattenedChildValues()->all()
                : [];

            foreach ($labels as $code => $label) {
                if (!isset($allowed['codes']) || in_array((string) $code, $allowed['codes'], true)) {
                    $values[$allowed['system'] . '|' . $code] = ['system' => $allowed['system'], 'code' => (string) $code, 'label' => $label];
                }
            }
        }

        return $values;
    }

    /**
     * Decoded settings of the configuration, empty when they are malformed.
     *
     * @param  array{settings: string|array}  $configuration
     * @return array
     */
    protected function settings(array $configuration): array
    {
        $settings = $configuration['settings'];

        return is_array($settings) ? $settings : (json_decode($settings, true) ?? []);
    }
}
