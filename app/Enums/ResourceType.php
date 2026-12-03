<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Codes of the eHealth/resources dictionary: the kind of resource a reference points to.
 */
enum ResourceType: string
{
    case EMPLOYEE = 'employee';
    case LEGAL_ENTITY = 'legal_entity';

    /**
     * Patient (person) a medical record is about.
     */
    case PATIENT = 'patient';

    /**
     * Encounter a medical record is based on.
     */
    case ENCOUNTER = 'encounter';

    /**
     * Episode of care, attached to a care plan as supporting info.
     */
    case EPISODE_OF_CARE = 'episode_of_care';

    /**
     * Identifier of the resource of this type with the given UUID, as the form value the Identifier DTOs map.
     *
     * @param  string  $uuid
     * @return array{value: string, type: array{coding: list<array{system: string, code: string}>}}
     */
    public function identifier(string $uuid): array
    {
        return ['value' => $uuid, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $this->value]]]];
    }
}
