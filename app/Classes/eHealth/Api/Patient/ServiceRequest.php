<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\Api\Responses\Collections\ProgramQualificationGetMany;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\ServiceRequestGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\ServiceRequestErrorTranslator;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Contracts\ApiErrorTranslator;
use App\Enums\ProgramQualificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ServiceRequest extends PatientApiBase
{
    /**
     * Endpoint of the actions the executor of a service request performs outside the patient context.
     */
    protected const string EXECUTOR_URL = '/api/service_requests';

    /**
     * Check the medical programs of a service request before it is created.
     *
     * @param  string  $patientId
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function prequalify(string $patientId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrograms(...));

        return $this->post(self::URL . "/$patientId/service_requests/prequalify", $payload);
    }

    /**
     * Create a service request from its signed content.
     *
     * @param  string  $patientId
     * @param  array{signed_data: string, signed_data_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function createSigned(string $patientId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->post(self::URL . "/$patientId/service_requests", $payload);
    }

    /**
     * Mark a service request as entered in error. The signed content is the service request as eHealth keeps it
     * with the status reason added.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array{signed_data: string, signed_data_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function cancel(string $patientId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::URL . "/$patientId/service_requests/$id/actions/cancel", $payload);
    }

    /**
     * Recall a service request that is no longer needed. The signed content is the service request as eHealth keeps it
     * with the status reason added.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array{signed_data: string, signed_data_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function recall(string $patientId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::URL . "/$patientId/service_requests/$id/actions/recall", $payload);
    }

    /**
     * Send the patient the SMS about an active service request again.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function resendSms(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::URL . "/$patientId/service_requests/$id/actions/resend");
    }

    /**
     * Get a page of the service requests of the patient.
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL . "/$patientId/service_requests", array_merge($this->options['query'], $query));
    }

    /**
     * Get a service request of the patient by its ID.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getById(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::URL . "/$patientId/service_requests/$id");
    }

    /**
     * Get a page of the service requests with the given requisition, whoever the patient is.
     *
     * @param  array{requisition: string, status?: string, page?: int, page_size?: int}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function searchForServiceRequestsByParams(array $query): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        return $this->get(self::EXECUTOR_URL, $query);
    }

    /**
     * Check whether the medical programs can be used for a created service request.
     *
     * @param  string  $id
     * @param  array{programs: list<array>}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function qualify(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrograms(...));

        return $this->post(self::EXECUTOR_URL . "/$id/actions/qualify", $payload);
    }

    /**
     * Take a service request into work by the legal entity and the employee given in the payload.
     *
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function process(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::EXECUTOR_URL . "/$id/actions/use", $payload);
    }

    /**
     * Release a service request taken into work. The request has no body.
     *
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function cancelUsage(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::EXECUTOR_URL . "/$id/actions/release");
    }

    /**
     * Complete a service request with the medical record it was fulfilled by.
     *
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function complete(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::EXECUTOR_URL . "/$id/actions/complete", $payload);
    }

    /**
     * Validate the service request, which eHealth returns by id and for a request it processes at once.
     *
     * @param  EHealthResponse  $response
     * @return ServiceRequestDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): ServiceRequestDetails
    {
        return new ServiceRequestDetails($this->validateServiceRequest($response->getData()));
    }

    /**
     * Validate the list of service requests.
     *
     * @param  EHealthResponse  $response
     * @return ServiceRequestGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): ServiceRequestGetMany
    {
        return new ServiceRequestGetMany(array_map($this->validateServiceRequest(...), $response->getData()));
    }

    /**
     * Validate the response to a request that creates or changes a service request. eHealth either processes
     * the request at once and returns the service request (201), or returns the job processing it (202).
     *
     * @param  EHealthResponse  $response
     * @return ServiceRequestDetails|array
     * @throws ValidationException
     */
    protected function validateSubmission(EHealthResponse $response): ServiceRequestDetails|array
    {
        return $response->getStatusCode() === Response::HTTP_CREATED
            ? $this->validateResponse($response)
            : $this->validateSubmittedJob($response);
    }

    /**
     * Validate the results of checking the medical programs.
     *
     * @param  EHealthResponse  $response
     * @return ProgramQualificationGetMany
     * @throws ValidationException
     */
    protected function validatePrograms(EHealthResponse $response): ProgramQualificationGetMany
    {
        $validator = Validator::make(['programs' => $response->getData()], [
            'programs' => ['present', 'array', 'list'],
            'programs.*.program_id' => ['required', 'uuid'],
            'programs.*.program_name' => ['required', 'string'],
            'programs.*.status' => ['required', Rule::enum(ProgramQualificationStatus::class)],
            'programs.*.rejection_reason' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Service request programs validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return new ProgramQualificationGetMany($validator->validate()['programs']);
    }

    /**
     * Validate a service request against the documented fields.
     *
     * @param  array  $serviceRequest
     * @return array
     * @throws ValidationException
     */
    protected function validateServiceRequest(array $serviceRequest): array
    {
        $validator = Validator::make($serviceRequest, $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Service request validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for the service request.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'id' => ['required', 'uuid'],
                'requisition' => ['required', 'string'],
                'status' => ['required', 'string'],
                'intent' => ['required', 'string'],
                'priority' => ['nullable', 'string'],
                'program_processing_status' => ['nullable', 'string'],
                'note' => ['nullable', 'string'],
                'patient_instruction' => ['nullable', 'string'],
                'explanatory_letter' => ['nullable', 'string'],
                'expiration_date' => ['nullable', 'date'],
                'occurrence_date_time' => ['nullable', 'date'],
                'inform_with' => ['nullable', 'array'],
                'inform_with.auth_method_id' => ['nullable', 'string'],
                'inserted_at' => ['nullable', 'date'],
                'updated_at' => ['nullable', 'date'],
            ],
            ValidationRuleBuilder::periodRules('occurrence_period'),
            ValidationRuleBuilder::codeableConceptRules('category', true),
            ValidationRuleBuilder::codeableConceptRules('performer_type'),
            ValidationRuleBuilder::codeableConceptRules('status_reason'),
            ValidationRuleBuilder::identifierRules('code', true),
            ValidationRuleBuilder::identifierRules('subject', true),
            ValidationRuleBuilder::identifierRules('requester_employee', true),
            ValidationRuleBuilder::identifierRules('requester_legal_entity', true),
            ValidationRuleBuilder::identifierRules('context'),
            ValidationRuleBuilder::identifierRules('program'),
            ValidationRuleBuilder::identifierRules('program_service'),
            ValidationRuleBuilder::identifierRules('performer'),
            ValidationRuleBuilder::identifierRules('location_reference'),
            ValidationRuleBuilder::identifierRules('used_by_employee'),
            ValidationRuleBuilder::identifierRules('used_by_legal_entity'),
            ValidationRuleBuilder::identifierRules('completed_with'),
            ValidationRuleBuilder::identifierCollectionRules('based_on'),
            ValidationRuleBuilder::identifierCollectionRules('reason_reference'),
            ValidationRuleBuilder::identifierCollectionRules('supporting_info'),
            ValidationRuleBuilder::identifierCollectionRules('permitted_resources'),
            ValidationRuleBuilder::identifierCollectionRules('specimens'),
            ValidationRuleBuilder::identifierCollectionRules('focus'),
            $this->quantityRules('quantity'),
            $this->quantityRules('remaining_quantity'),
            $this->historyRules(),
            $this->identityRules()
        );
    }

    /**
     * List of validation rules for a quantity.
     *
     * @param  string  $field
     * @return array
     */
    protected function quantityRules(string $field): array
    {
        return [
            $field => ['nullable', 'array'],
            "$field.value" => ["required_with:$field", 'numeric'],
            "$field.system" => ["required_with:$field", 'string'],
            "$field.code" => ["required_with:$field", 'string'],
            "$field.unit" => ['nullable', 'string'],
        ];
    }

    /**
     * List of validation rules for the histories of the statuses and of the executors.
     *
     * @return array
     */
    protected function historyRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'status_history' => ['nullable', 'array'],
                'status_history.*.status' => ['required', 'string'],
                'status_history.*.inserted_at' => ['required', 'date'],
                'program_processing_status_history' => ['nullable', 'array'],
                'program_processing_status_history.*.program_processing_status' => ['required', 'string'],
                'program_processing_status_history.*.inserted_at' => ['required', 'date'],
                'program_processing_status_history.*.inserted_by' => ['required', 'string'],
                'used_by_employee_history' => ['nullable', 'array'],
                'used_by_employee_history.*.inserted_at' => ['required', 'date'],
                'used_by_employee_history.*.inserted_by' => ['required', 'string'],
                'used_by_legal_entity_history' => ['nullable', 'array'],
                'used_by_legal_entity_history.*.inserted_at' => ['required', 'date'],
                'used_by_legal_entity_history.*.inserted_by' => ['required', 'string'],
            ],
            ValidationRuleBuilder::codeableConceptRules('status_history.*.status_reason'),
            ValidationRuleBuilder::identifierRules('used_by_employee_history.*.used_by_employee', true),
            ValidationRuleBuilder::identifierRules('used_by_legal_entity_history.*.used_by_legal_entity', true)
        );
    }

    /**
     * List of validation rules for the identity of the patient, returned only by the search by requisition.
     *
     * @return array
     */
    protected function identityRules(): array
    {
        return [
            'identity' => ['nullable', 'array'],
            'identity.last_name' => ['nullable', 'string'],
            'identity.first_name' => ['nullable', 'string'],
            'identity.second_name' => ['nullable', 'string'],
            'identity.gender' => ['nullable', 'string'],
            'identity.age' => ['nullable', 'integer'],
        ];
    }

    /**
     * Get the translator of the errors eHealth refuses a service request with.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new ServiceRequestErrorTranslator();
    }
}
