<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Patient\PatientApiBase;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Errors\MedicalEventsErrorTranslator;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Contracts\ApiErrorTranslator;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CarePlan extends PatientApiBase
{
    protected const string URL = '/api/care_plans';

    /**
     * Create a care plan for the patient from its signed content.
     *
     * @param  string  $patientId
     * @param  array{signed_data: string, signed_data_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/care-plan/POST/api/patients/%7Bpatient_id%7D/care_plans
     */
    public function create(string $patientId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->post(parent::URL . "/$patientId/care_plans", $payload);
    }

    /**
     * Get Care Plans by search parameters.
     *
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getMany(array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL, $query);
    }

    /**
     * Get a specific Care Plan by Patient ID and Care Plan ID.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/care-plan/GET/api/patients/%7Bpatient_id%7D/care_plans/%7Bid%7D
     */
    public function getDetails(string $patientId, string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get("/api/patients/{$patientId}/care_plans/{$id}", $query);
    }

    /**
     * Cancel a Care Plan.
     * Note: This requires a Digital Signature (DS).
     * The payload must contain 'signed_content' which is the Care Plan object (without activities) + status_reason, signed by KEП.
     *
     * @param  string  $personId
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function cancel(string $personId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch("/api/patients/$personId/care_plans/$id/actions/cancel", $payload);
    }

    /**
     * Complete a Care Plan.
     * Note: This does NOT require a Digital Signature (DS).
     * The payload just needs to contain 'status_reason'.
     *
     * @param  string  $personId
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function complete(string $personId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch("/api/patients/$personId/care_plans/$id/actions/complete", $payload);
    }

    /**
     * Get Care Plans by search parameters.
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        return $this->get("/api/patients/$patientId/care_plans", $query);
    }

    /**
     * Get a list of summary info about care plans.
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://medicaleventsmisapi.docs.apiary.io/#reference/medical-events/patient-summary/get-care-plans
     */
    public function getSummary(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge($this->options['query'], $query);

        return $this->get("/api/patients/$patientId/summary/care_plans", $mergedQuery);
    }

    /**
     * Validate the whole care plan, which eHealth returns by id and for a request it processes at once.
     *
     * @param  EHealthResponse  $response
     * @return CarePlanDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): CarePlanDetails
    {
        return new CarePlanDetails($this->validateCarePlan($response->getData(), $this->validationRules()));
    }

    /**
     * Validate the list of care plans, each holding only a part of the care plan fields.
     *
     * @param  EHealthResponse  $response
     * @return CarePlanGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): CarePlanGetMany
    {
        return new CarePlanGetMany(array_map(
            fn (array $carePlan): array => $this->validateCarePlan($carePlan, $this->listValidationRules()),
            $response->getData()
        ));
    }

    /**
     * Validate the response to a request that creates, cancels or completes a care plan. eHealth either processes
     * the request at once and returns the care plan (201), or returns the job processing it (202).
     *
     * @param  EHealthResponse  $response
     * @return CarePlanDetails|array
     * @throws ValidationException
     */
    protected function validateSubmission(EHealthResponse $response): CarePlanDetails|array
    {
        return $response->getStatusCode() === Response::HTTP_CREATED
            ? $this->validateResponse($response)
            : $this->validateSubmittedJob($response);
    }

    /**
     * Validate a care plan against the given rules.
     *
     * @param  array  $carePlan
     * @param  array  $rules
     * @return array
     * @throws ValidationException
     */
    protected function validateCarePlan(array $carePlan, array $rules): array
    {
        $validator = Validator::make($carePlan, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Care plan validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for the whole care plan.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return ValidationRuleBuilder::merge(
            $this->listValidationRules(),
            [
                'title' => ['required', 'string'],
                'description' => ['nullable', 'string'],
                'note' => ['nullable', 'string'],
                'addresses' => ['present', 'array'],
                'addresses.*.coding' => ['nullable', 'array'],
                'addresses.*.coding.*.system' => ['required', 'string'],
                'addresses.*.coding.*.code' => ['required', 'string'],
                'addresses.*.text' => ['nullable', 'string'],
                'inform_with' => ['nullable', 'array'],
                'inform_with.auth_method_id' => ['nullable', 'string'],
                'status_history' => ['nullable', 'array'],
                'status_history.*.status' => ['required', 'string'],
                'status_history.*.inserted_at' => ['required', 'date'],
                'status_history.*.inserted_by' => ['required', 'string'],
                'inserted_at' => ['required', 'date'],
                'inserted_by' => ['required', 'string'],
                'updated_at' => ['required', 'date'],
                'updated_by' => ['required', 'string'],
            ],
            ValidationRuleBuilder::codeableConceptRules('category', true),
            ValidationRuleBuilder::codeableConceptRules('status_history.*.status_reason'),
            ValidationRuleBuilder::identifierCollectionRules('supporting_info'),
            ValidationRuleBuilder::identifierCollectionRules('contributor')
        );
    }

    /**
     * List of validation rules for the fields a care plan has in a list.
     * The title is not documented for a list, so it is accepted but not required.
     *
     * @return array
     */
    protected function listValidationRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'id' => ['required', 'uuid'],
                'status' => ['required', 'string'],
                'title' => ['nullable', 'string'],
                'requisition' => ['required', 'string'],
                'intent' => ['required', 'string'],
            ],
            ValidationRuleBuilder::periodRules('period', true),
            ValidationRuleBuilder::codeableConceptRules('terms_of_service', true),
            ValidationRuleBuilder::identifierRules('author', true),
            ValidationRuleBuilder::identifierRules('subject', true),
            ValidationRuleBuilder::identifierRules('encounter', true),
            ValidationRuleBuilder::identifierRules('managing_organization', true),
            ValidationRuleBuilder::identifierRules('based_on'),
            ValidationRuleBuilder::identifierRules('part_of')
        );
    }

    /**
     * Get the translator of the errors the medical events resources return.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new MedicalEventsErrorTranslator();
    }
}
