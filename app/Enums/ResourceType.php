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
     * Procedure, attached to a care plan as a supporting medical record.
     */
    case PROCEDURE = 'procedure';

    /**
     * Diagnostic report, attached to a care plan as a supporting medical record.
     */
    case DIAGNOSTIC_REPORT = 'diagnostic_report';

    /**
     * Identifier of a resource of this type in the structure the Identifier DTOs are mapped from.
     * The eHealth/resources coding is described only here, for both the stored and the eHealth references.
     *
     * @param  string  $uuid  UUID of the referenced resource
     * @return array{value: string, type: array{coding: list<array{system: string, code: string}>}}
     */
    public function identifier(string $uuid): array
    {
        return ['value' => $uuid, 'type' => ['coding' => [['system' => 'eHealth/resources', 'code' => $this->value]]]];
    }
}
