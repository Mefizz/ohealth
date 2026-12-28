<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\Api\Patient\PatientApiBase;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityDetails;
use App\Classes\eHealth\Api\Responses\Collections\CarePlanActivityGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Enums\CarePlanActivityKind;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class CarePlanActivity extends PatientApiBase
{
    /**
     * Check the medical programs of an activity before it is created.
     *
     * @param  string  $patientId
     * @param  string  $carePlanId
     * @param  array{activity: array, programs: list<array>}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/care-plan/POST/api/patients/%7Bpatient_id%7D/care_plans/%7Bcare_plan_id%7D/activities/prequalify
     */
    public function prequalify(string $patientId, string $carePlanId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrograms(...));

        return $this->post(self::URL . "/$patientId/care_plans/$carePlanId/activities/prequalify", $payload);
    }

    /**
     * Create an activity of the care plan from its signed content.
     *
     * @param  string  $patientId
     * @param  string  $carePlanId
     * @param  array{signed_data: string, signed_data_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * @see https://docs-preprod.ehealth.gov.ua/medical-events/tag/care-plan/POST/api/patients/%7Bpatient_id%7D/care_plans/%7Bcare_plan_id%7D/activities
     */
    public function create(string $patientId, string $carePlanId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->post(self::URL . "/$patientId/care_plans/$carePlanId/activities", $payload);
    }

    /**
     * Cancel an activity. The signed content is the activity as eHealth keeps it with the status reason added.
     *
     * @param  string  $patientId
     * @param  string  $carePlanId
     * @param  string  $activityId
     * @param  array{signed_data: string, signed_data_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function cancel(string $patientId, string $carePlanId, string $activityId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::URL . "/$patientId/care_plans/$carePlanId/activities/$activityId/actions/cancel", $payload);
    }

    /**
     * Complete an activity with its outcome. The request is not signed.
     *
     * @param  string  $patientId
     * @param  string  $carePlanId
     * @param  string  $activityId
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function complete(string $patientId, string $carePlanId, string $activityId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmission(...));

        return $this->patch(self::URL . "/$patientId/care_plans/$carePlanId/activities/$activityId/actions/complete", $payload);
    }

    /**
     * Get a page of the activities of the care plan.
     *
     * @param  string  $patientId
     * @param  string  $carePlanId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getSummary(string $patientId, string $carePlanId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        return $this->get(self::URL . "/$patientId/care_plans/$carePlanId/activities", $query);
    }

    /**
     * Get an activity of the care plan by its ID.
     *
     * @param  string  $patientId
     * @param  string  $carePlanId
     * @param  string  $activityId
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getDetails(string $patientId, string $carePlanId, string $activityId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::URL . "/$patientId/care_plans/$carePlanId/activities/$activityId");
    }

    /**
     * Validate the activity, which eHealth returns by id and for a request it processes at once.
     *
     * @param  EHealthResponse  $response
     * @return CarePlanActivityDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): CarePlanActivityDetails
    {
        return new CarePlanActivityDetails($this->validateActivity($response->getData()));
    }

    /**
     * Validate the list of activities.
     *
     * @param  EHealthResponse  $response
     * @return CarePlanActivityGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): CarePlanActivityGetMany
    {
        return new CarePlanActivityGetMany(array_map($this->validateActivity(...), $response->getData()));
    }

    /**
     * Validate the response to a request that creates, cancels or completes an activity. eHealth either processes
     * the request at once and returns the activity (201), or returns the job processing it (202).
     *
     * @param  EHealthResponse  $response
     * @return CarePlanActivityDetails|array
     * @throws ValidationException
     */
    protected function validateSubmission(EHealthResponse $response): CarePlanActivityDetails|array
    {
        return $response->getStatusCode() === Response::HTTP_CREATED
            ? $this->validateResponse($response)
            : $this->validateSubmittedJob($response);
    }

    /**
     * Validate an activity against the documented fields.
     *
     * @param  array  $activity
     * @return array
     * @throws ValidationException
     */
    protected function validateActivity(array $activity): array
    {
        $validator = Validator::make($activity, $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Care plan activity validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for the activity.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'id' => ['required', 'uuid'],
                'detail' => ['required', 'array'],
                'detail.kind' => ['required', 'string', Rule::enum(CarePlanActivityKind::class)],
                'detail.status' => ['required', 'string'],
                'detail.description' => ['nullable', 'string'],
                'detail.do_not_perform' => ['required', 'boolean'],
                'detail.remaining_quantity_type' => ['required', 'string'],
                'detail.scheduled_timing' => ['nullable', 'array'],
                'detail.scheduled_string' => ['nullable', 'string'],
                'inserted_at' => ['required', 'date'],
                'inserted_by' => ['required', 'string'],
                'updated_at' => ['required', 'date'],
                'updated_by' => ['required', 'string'],
            ],
            ValidationRuleBuilder::identifierCollectionRules('author', true),
            ValidationRuleBuilder::identifierRules('care_plan', true),
            ValidationRuleBuilder::identifierCollectionRules('outcome_reference'),
            ValidationRuleBuilder::codeableConceptCollectionRules('outcome_codeable_concept'),
            ValidationRuleBuilder::identifierRules('detail.product_reference'),
            ValidationRuleBuilder::codeableConceptRules('detail.product_codeable_concept'),
            [
                'detail.product_reference' => ['nullable', 'required_without:detail.product_codeable_concept', 'array'],
                'detail.product_codeable_concept' => ['nullable', 'required_without:detail.product_reference', 'array'],
            ],
            ValidationRuleBuilder::codeableConceptCollectionRules('detail.reason_code'),
            ValidationRuleBuilder::identifierCollectionRules('detail.reason_reference'),
            ValidationRuleBuilder::codeableConceptCollectionRules('detail.goal'),
            ValidationRuleBuilder::identifierRules('detail.location'),
            ValidationRuleBuilder::identifierRules('detail.performer'),
            ValidationRuleBuilder::identifierRules('detail.program'),
            ValidationRuleBuilder::codeableConceptRules('detail.status_reason'),
            ValidationRuleBuilder::periodRules('detail.scheduled_period'),
            $this->quantityRules('detail.quantity'),
            $this->quantityRules('detail.daily_amount'),
            $this->quantityRules('detail.remaining_quantity')
        );
    }

    /**
     * List of validation rules for a quantity. Old activities have only its value.
     *
     * @param  string  $field
     * @return array
     */
    protected function quantityRules(string $field): array
    {
        return [
            $field => ['nullable', 'array'],
            "$field.value" => ["required_with:$field", 'numeric'],
            "$field.system" => ['nullable', 'string'],
            "$field.code" => ['nullable', 'string'],
            "$field.unit" => ['nullable', 'string'],
        ];
    }
}
