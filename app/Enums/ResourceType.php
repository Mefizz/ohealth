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
    case PATIENT = 'patient';
    case ENCOUNTER = 'encounter';
    case EPISODE_OF_CARE = 'episode_of_care';
    case DIVISION = 'division';
    case MEDICAL_PROGRAM = 'medical_program';
    case PROCEDURE = 'procedure';
    case DIAGNOSTIC_REPORT = 'diagnostic_report';
    case CONDITION = 'condition';
    case OBSERVATION = 'observation';
    case CLINICAL_IMPRESSION = 'clinical_impression';
    case MEDICATION = 'medication';
    case DEVICE_DEFINITION = 'device_definition';
    case SERVICE = 'service';
    case SERVICE_GROUP = 'service_group';
    case CARE_PLAN = 'care_plan';
    case ACTIVITY = 'activity';
}
