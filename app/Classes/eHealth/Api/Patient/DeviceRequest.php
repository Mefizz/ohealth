<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\DeviceRequestGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\ValidationRuleBuilder;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DeviceRequest extends PatientApiBase
{
    /**
     * Check the medical programs of a device request before it is created.
     *
     * @param  string  $patientId
     * @param  array{device_request: array, programs: list<array>}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function prequalify(string $patientId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrograms(...));

        return $this->post(self::URL . "/$patientId/device_requests/prequalify", $payload);
    }

    /**
     * Create a device request from its signed content.
     *
     * @param  string  $patientId
     * @param  array{signed_data: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function createSigned(string $patientId, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->post(self::URL . "/$patientId/device_requests", $payload);
    }

    /**
     * Get a device request of the patient by its ID.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getById(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::URL . "/$patientId/device_requests/$id");
    }

    /**
     * Get a page of the device requests of the patient.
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

        return $this->get(self::URL . "/$patientId/device_requests", array_merge($this->options['query'], $query));
    }

    /**
     * Send the patient the SMS about an active device request again.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function resendSms(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$patientId/device_requests/$id/actions/resend");
    }

    /**
     * Revoke an active device request. The signed content is the device request as eHealth keeps it with the status
     * reason added.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array{signed_data: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function revoke(string $patientId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$patientId/device_requests/$id/actions/revoke", $payload);
    }

    /**
     * Mark a device request as entered in error. The signed content is the device request as eHealth keeps it with
     * the status reason added.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array{signed_data: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function markInError(string $patientId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$patientId/device_requests/$id/actions/mark_in_error", $payload);
    }

    /**
     * Complete an active device request issued without a quantity.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function complete(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSubmittedJob(...));

        return $this->patch(self::URL . "/$patientId/device_requests/$id/actions/complete");
    }

    /**
     * Validate the device request returned by its ID. The authentication method and the redemption code of the patient
     * come beside the device request and are kept under the "urgent" key.
     *
     * @param  EHealthResponse  $response
     * @return DeviceRequestDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): DeviceRequestDetails
    {
        return new DeviceRequestDetails([
            ...$this->validateDeviceRequest($response->getData()),
            ...$this->validateUrgent($response),
        ]);
    }

    /**
     * Validate the authentication method and the redemption code of the patient.
     *
     * @param  EHealthResponse  $response
     * @return array{urgent?: array}
     * @throws ValidationException
     */
    protected function validateUrgent(EHealthResponse $response): array
    {
        return Validator::validate(array_filter(['urgent' => $response->getUrgent()]), [
            'urgent' => ['nullable', 'array'],
            'urgent.authentication_method_current' => ['nullable', 'array'],
            'urgent.authentication_method_current.type' => ['nullable', 'string'],
            'urgent.authentication_method_current.phone_number' => ['nullable', 'string'],
            'urgent.verification_code' => ['nullable', 'string'],
        ]);
    }

    /**
     * Validate the list of device requests.
     *
     * @param  EHealthResponse  $response
     * @return DeviceRequestGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): DeviceRequestGetMany
    {
        return new DeviceRequestGetMany(array_map($this->validateDeviceRequest(...), $response->getData()));
    }

    /**
     * Validate a device request against the documented fields.
     *
     * @param  array  $deviceRequest
     * @return array
     * @throws ValidationException
     */
    protected function validateDeviceRequest(array $deviceRequest): array
    {
        $validator = Validator::make($deviceRequest, $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Device request validation failed: ' . implode(', ', $validator->errors()->all()),
            );
        }

        return $validator->validate();
    }

    /**
     * List of validation rules for the device request. The device is given either by its type or by its model.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return array_replace(
            ValidationRuleBuilder::merge(
                [
                    'id' => ['required', 'uuid'],
                    'requisition' => ['required', 'string'],
                    'status' => ['required', 'string'],
                    'intent' => ['required', 'string'],
                    'priority' => ['nullable', 'string'],
                    'note' => ['nullable', 'string'],
                    'authored_on' => ['required', 'date'],
                    'dispense_valid_to' => ['nullable', 'date'],
                    'occurrence_period' => ['required', 'array'],
                    'occurrence_period.start' => ['required', 'date'],
                    'occurrence_period.end' => ['nullable', 'date'],
                    'inform_with' => ['nullable', 'string'],
                    'inserted_at' => ['nullable', 'date'],
                    'updated_at' => ['nullable', 'date'],
                ],
                ValidationRuleBuilder::codeableConceptRules('code'),
                ValidationRuleBuilder::codeableConceptRules('status_reason'),
                ValidationRuleBuilder::identifierRules('code_reference'),
                ValidationRuleBuilder::identifierRules('encounter', true),
                ValidationRuleBuilder::identifierRules('subject', true),
                ValidationRuleBuilder::identifierRules('requester', true),
                ValidationRuleBuilder::identifierRules('requester_legal_entity', true),
                ValidationRuleBuilder::identifierRules('program'),
                ValidationRuleBuilder::identifierRules('performer'),
                ValidationRuleBuilder::identifierCollectionRules('based_on'),
                ValidationRuleBuilder::identifierCollectionRules('reason'),
                ValidationRuleBuilder::identifierCollectionRules('supporting_info'),
                $this->quantityRules('quantity'),
                $this->quantityRules('remaining_quantity'),
                $this->parameterRules(),
            ),
            [
                'code' => ['required_without:code_reference', 'array'],
                'code_reference' => ['required_without:code', 'array'],
            ],
        );
    }

    /**
     * List of validation rules for the parameters of the device. A parameter has one of the values.
     *
     * @return array
     */
    protected function parameterRules(): array
    {
        return ValidationRuleBuilder::merge(
            [
                'parameter' => ['nullable', 'array'],
                'parameter.*.value_boolean' => ['nullable', 'boolean'],
                'parameter.*.value_string' => ['nullable', 'string'],
                'parameter.*.value_range' => ['nullable', 'array'],
            ],
            ValidationRuleBuilder::codeableConceptRules('parameter.*.code', true),
            ValidationRuleBuilder::codeableConceptRules('parameter.*.value_codeable_concept'),
            $this->quantityRules('parameter.*.value_quantity'),
            $this->quantityRules('parameter.*.value_range.low'),
            $this->quantityRules('parameter.*.value_range.high'),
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
            "$field.comparator" => ['nullable', 'string'],
            "$field.system" => ["required_with:$field", 'string'],
            "$field.code" => ["required_with:$field", 'string'],
            "$field.unit" => ['nullable', 'string'],
        ];
    }
}
