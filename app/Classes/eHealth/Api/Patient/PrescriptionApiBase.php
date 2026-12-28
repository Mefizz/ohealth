<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\ValidationRuleBuilder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Base of the medication request and medication request request clients: eHealth describes both resources
 * with the same fields.
 */
abstract class PrescriptionApiBase extends PatientApiBase
{
    protected const string PERSON_URL = '/api/persons';

    protected const string CARE_PLAN_URL = '/api/care_plans';

    /**
     * Validate a single resource.
     *
     * @param  EHealthResponse  $response
     * @return MedicationRequestDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): MedicationRequestDetails
    {
        return new MedicationRequestDetails($this->validateResource($response->getData()));
    }

    /**
     * Validate a list of resources.
     *
     * @param  EHealthResponse  $response
     * @return MedicationRequestGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): MedicationRequestGetMany
    {
        return new MedicationRequestGetMany(array_map($this->validateResource(...), array_values($response->getData())));
    }

    /**
     * Validate a resource against the documented fields.
     *
     * @param  array  $resource
     * @return array
     * @throws ValidationException
     */
    protected function validateResource(array $resource): array
    {
        $validator = Validator::make($resource, $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                class_basename($this) . ' validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for the resource.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'id' => ['required', 'uuid'],
                'status' => ['required', 'string'],
                'request_number' => ['nullable', 'string'],
                'intent' => ['required', 'string'],
                'category' => ['required', 'string'],
                'priority' => ['nullable', 'string'],
                'note' => ['nullable', 'string'],
                'inform_with' => ['nullable', 'string'],
                'created_at' => ['required', 'date'],
                'started_at' => ['required', 'date'],
                'ended_at' => ['required', 'date'],
                'dispense_valid_from' => ['nullable', 'date'],
                'dispense_valid_to' => ['nullable', 'date'],
                'container_dosage' => ['nullable', 'array'],
                'container_dosage.system' => ['required_with:container_dosage', 'string'],
                'container_dosage.code' => ['required_with:container_dosage', 'string'],
                'container_dosage.value' => ['required_with:container_dosage', 'numeric'],
            ],
            $this->participantRules(),
            $this->medicationRules(),
            $this->dosageRules(),
            $this->closingRules(),
            ValidationRuleBuilder::identifierRules('context'),
            ValidationRuleBuilder::identifierRules('prior_prescription'),
            ValidationRuleBuilder::identifierCollectionRules('based_on'),
        );
    }

    /**
     * List of validation rules for the patient, the author and the place the resource is issued in.
     *
     * @return array
     */
    protected function participantRules(): array
    {
        return [
            'person' => ['required', 'array'],
            'person.id' => ['required', 'uuid'],
            'person.short_name' => ['nullable', 'string'],
            'person.age' => ['nullable', 'numeric'],
            'employee' => ['required', 'array'],
            'employee.id' => ['required', 'uuid'],
            'employee.position' => ['nullable', 'string'],
            'employee.party' => ['nullable', 'array'],
            'employee.party.first_name' => ['nullable', 'string'],
            'employee.party.last_name' => ['nullable', 'string'],
            'employee.party.second_name' => ['nullable', 'string'],
            'division' => ['required', 'array'],
            'division.id' => ['required', 'uuid'],
            'division.name' => ['nullable', 'string'],
            'legal_entity' => ['required', 'array'],
            'legal_entity.id' => ['required', 'uuid'],
            'legal_entity.name' => ['nullable', 'string'],
        ];
    }

    /**
     * List of validation rules for the medication and the medical program it is issued under.
     *
     * @return array
     */
    protected function medicationRules(): array
    {
        return [
            'medication_info' => ['required', 'array'],
            'medication_info.medication_id' => ['required', 'uuid'],
            'medication_info.medication_name' => ['required', 'string'],
            'medication_info.form' => ['nullable', 'string'],
            'medication_info.medication_qty' => ['required', 'numeric'],
            'medication_info.medication_remaining_qty' => ['nullable', 'numeric'],
            'medical_program' => ['nullable', 'array'],
            'medical_program.id' => ['required_with:medical_program', 'uuid'],
            'medical_program.name' => ['required_with:medical_program', 'string'],
            'medical_program.funding_source' => ['nullable', 'string'],
            'medical_program.mr_blank_type' => ['nullable', 'string'],
        ];
    }

    /**
     * List of validation rules for the dosage instructions.
     *
     * @return array
     */
    protected function dosageRules(): array
    {
        $field = 'dosage_instruction.*';

        return ValidationRuleBuilder::merge(
            [
                'dosage_instruction' => ['required', 'array', 'list'],
                "$field.sequence" => ['required', 'integer'],
                "$field.text" => ['required', 'string'],
                "$field.patient_instruction" => ['nullable', 'string'],
                "$field.additional_instruction" => ['nullable', 'array'],
                "$field.timing" => ['nullable', 'array'],
                "$field.as_needed_boolean" => ['nullable', 'boolean'],
                "$field.dose_and_rate" => ['nullable', 'array'],
                "$field.max_dose_per_period" => ['nullable', 'array'],
                "$field.max_dose_per_administration" => ['nullable', 'array'],
                "$field.max_dose_per_lifetime" => ['nullable', 'array'],
            ],
            ValidationRuleBuilder::codeableConceptRules("$field.as_needed_codeable_concept"),
            ValidationRuleBuilder::codeableConceptRules("$field.site"),
            ValidationRuleBuilder::codeableConceptRules("$field.route"),
            ValidationRuleBuilder::codeableConceptRules("$field.method"),
        );
    }

    /**
     * List of validation rules for the reasons the resource is rejected or blocked with.
     *
     * @return array
     */
    protected function closingRules(): array
    {
        return [
            'rejected_at' => ['nullable', 'date'],
            'rejected_by' => ['nullable', 'string'],
            'reject_reason' => ['nullable', 'string'],
            'reject_reason_code' => ['nullable', 'string'],
            'block_reason' => ['nullable', 'string'],
            'block_reason_code' => ['nullable', 'string'],
            'blocked_to' => ['nullable', 'date'],
            'blocked_by_legal_entity' => ['nullable', 'array'],
            'blocked_by_legal_entity.id' => ['required_with:blocked_by_legal_entity', 'uuid'],
            'blocked_by_legal_entity.name' => ['nullable', 'string'],
        ];
    }
}
