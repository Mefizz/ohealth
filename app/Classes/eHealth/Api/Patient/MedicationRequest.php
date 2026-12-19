<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestDetails;
use App\Classes\eHealth\Api\Responses\Collections\MedicationRequestGetMany;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MedicationRequest extends PatientApiBase
{
    /**
     * Create a Medication Request Request (Заявка на виписування рецепту).
     *
     * @param  string  $patientId
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function createRequest(array $payload): PromiseInterface|EHealthResponse
    {
        return $this->post('/api/medication_request_requests', $payload);
    }

    /**
     * Sign a Medication Request Request (Підпис заявки КЕП).
     *
     * @param  string  $patientId
     * @param  string  $requestId
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function signRequest(string $requestId, array $payload): PromiseInterface|EHealthResponse
    {
        if (isset($payload['signed_content']) && !isset($payload['signed_medication_request_request'])) {
            $payload['signed_medication_request_request'] = $payload['signed_content'];
            unset($payload['signed_content']);
        }
        if (!isset($payload['signed_content_encoding'])) {
            $payload['signed_content_encoding'] = 'base64';
        }

        return $this->patch("/api/medication_request_requests/{$requestId}/actions/sign", $payload);
    }

    /**
     * Cancel a Medication Request (Скасування рецепту).
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array  $payload  Requires 'status_reason' and optional KEP signature info
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function cancel(string $patientId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/persons/{$patientId}/medication_requests/{$id}/actions/cancel", $payload);
    }

    /**
     * Get a specific Medication Request by ID.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getById(string $patientId, string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));

        return $this->get("/api/persons/{$patientId}/medication_requests/{$id}", $query);
    }

    /**
     * Get Medication Requests by search parameters.
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $mergedQuery = array_merge($this->options['query'], $query);
        $this->setValidator($this->validateMany(...));

        return $this->get("/api/persons/{$patientId}/medication_requests", $mergedQuery);
    }

    /**
     * Get Medication Request Requests by search parameters.
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getRequestsBySearchParams(string $patientId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $mergedQuery = array_merge($this->options['query'], $query);
        $this->setValidator($this->validateMany(...));

        return $this->get("/api/persons/{$patientId}/medication_request_requests", $mergedQuery);
    }

    /**
     * Resend SMS code for Medication Request.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     */
    public function resendOtp(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        return $this->resendSms($patientId, $id);
    }

    /**
     * Resend SMS code for active Medication Request (API-005-043-0005).
     *
     * @param  string  $patientId  Included for backwards compatibility with call sites; active MR actions use root URL in ESOZ.
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     */
    public function resendSms(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        return $this->post("/api/medication_requests/{$id}/actions/resend", []);
    }

    /**
     * Pre-qualify medication request data before creation.
     *
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function prequalify(array $payload): PromiseInterface|EHealthResponse
    {
        return $this->post('/api/medication_request_requests/prequalify', $payload);
    }

    /**
     * Reject a Medication Request Request (Відхилення заявки).
     *
     * @param  string  $requestId
     * @return PromiseInterface|EHealthResponse
     */
    public function rejectRequest(string $requestId): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/medication_request_requests/{$requestId}/actions/reject", []);
    }

    /**
     * Reject a Medication Request (Відхилення активного рецепту).
     *
     * API-005-043-0006 request schema allows only signed_medication_reject and
     * signed_content_encoding. reject_reason_code / reject_reason belong in the
     * KEP-signed blob (the stored Medication Request plus those two fields).
     *
     * @param  string  $patientId  Included for signature compatibility; active MR actions in ESOZ use root path.
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function reject(string $patientId, string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $signed = $payload['signed_medication_reject'] ?? ($payload['signed_content'] ?? ($payload['signed_data'] ?? null));

        return $this->patch("/api/medication_requests/{$id}/actions/reject", [
            'signed_medication_reject' => $signed,
            'signed_content_encoding' => $payload['signed_content_encoding'] ?? 'base64',
        ]);
    }

    /**
     * Check the medical programs of a medication request in the pharmacy before it is dispensed.
     *
     * @param  string  $id
     * @param  array{division_id: string, programs: list<array{id: string}>}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function qualify(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrograms(...));

        return $this->post("/api/medication_requests/{$id}/actions/qualify", $payload);
    }

    /**
     * Get Medication Requests in Care Plan context.
     *
     * @param  string  $carePlanId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     */
    public function getByCarePlan(string $carePlanId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));

        return $this->get("/api/care_plans/{$carePlanId}/medication_requests", $query);
    }

    /**
     * Get Medication Request details (including dispensing records / погашення).
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     */
    public function getDetails(string $patientId, string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        return $this->get("/api/persons/{$patientId}/medication_requests/{$id}/medication_dispenses", $query);
    }

    /**
     * Get Medication Request printout form.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     */
    public function getPrintoutForm(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        return $this->get("/api/persons/{$patientId}/medication_requests/{$id}/printout_form", []);
    }

    /**
     * Block an active Medication Request (Заблокувати рецепт).
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function block(string $patientId, string $id, array $payload = []): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/medication_requests/{$id}/actions/block", $payload);
    }

    /**
     * Unblock a blocked Medication Request (Розблокувати рецепт).
     *
     * @param  string  $patientId
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function unblock(string $patientId, string $id, array $payload = []): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/medication_requests/{$id}/actions/unblock", $payload);
    }

    /**
     * Get Medication Request details in composition context.
     *
     * @param  string  $patientId
     * @param  string  $compositionId
     * @param  string  $id
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     */
    public function getInCompositionContext(string $patientId, string $compositionId, string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        return $this->get("/api/persons/{$patientId}/compositions/{$compositionId}/medication_requests/{$id}", $query);
    }

    /**
     * Get Medication Request by ID by pharmacy user.
     *
     * @param  string  $id
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     */
    public function getByIdByPharmacy(string $id, array $query = []): PromiseInterface|EHealthResponse
    {
        return $this->get("/api/pharmacy/medication_requests/{$id}", $query);
    }

    /**
     * Block Medication Request by pharmacy user.
     *
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function blockByPharmacy(string $id, array $payload = []): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/pharmacy/medication_requests/{$id}/actions/block", $payload);
    }

    /**
     * Unblock Medication Request by pharmacy user.
     *
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function unblockByPharmacy(string $id, array $payload = []): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/pharmacy/medication_requests/{$id}/actions/unblock", $payload);
    }

    /**
     * Reject Medication Request by pharmacy user.
     *
     * @param  string  $id
     * @param  array  $payload
     * @return PromiseInterface|EHealthResponse
     */
    public function rejectByPharmacy(string $id, array $payload = []): PromiseInterface|EHealthResponse
    {
        return $this->patch("/api/pharmacy/medication_requests/{$id}/actions/reject", $payload);
    }

    /**
     * Find the medication requests with the given number as a pharmacy user.
     *
     * @param  array{request_number: string}  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function searchByPharmacy(array $query): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePharmacyMany(...));

        return $this->get('/api/pharmacy/medication_requests', $query);
    }

    /**
     * Validate the list of medication requests found by a pharmacy user.
     *
     * @param  EHealthResponse  $response
     * @return MedicationRequestGetMany
     * @throws ValidationException
     */
    protected function validatePharmacyMany(EHealthResponse $response): MedicationRequestGetMany
    {
        return new MedicationRequestGetMany(
            array_map($this->validatePharmacyMedicationRequest(...), $response->getData())
        );
    }

    /**
     * Validate a medication request against the fields documented for a pharmacy user.
     *
     * @param  array  $medicationRequest
     * @return MedicationRequestDetails
     * @throws ValidationException
     */
    protected function validatePharmacyMedicationRequest(array $medicationRequest): MedicationRequestDetails
    {
        $validator = Validator::make($medicationRequest, $this->pharmacyValidationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Pharmacy medication request validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return new MedicationRequestDetails($validator->validate());
    }

    /**
     * List of validation rules for the medication request returned to a pharmacy user.
     *
     * @return array
     */
    protected function pharmacyValidationRules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'status' => ['required', 'string'],
            'request_number' => ['nullable', 'string'],
            'created_at' => ['required', 'date'],
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date'],
            'dispense_valid_from' => ['required', 'date'],
            'dispense_valid_to' => ['required', 'date'],
            'intent' => ['required', 'string'],
            'category' => ['required', 'string'],
            'priority' => ['nullable', 'string'],
            'note' => ['nullable', 'string'],
            'reject_reason' => ['nullable', 'string'],
            'reject_reason_code' => ['nullable', 'string'],
            'block_reason' => ['nullable', 'string'],
            'block_reason_code' => ['nullable', 'string'],
            'blocked_to' => ['nullable', 'date'],
            'person' => ['required', 'array'],
            'person.short_name' => ['required', 'string'],
            'person.age' => ['required', 'numeric'],
            'medical_program' => ['required', 'array'],
            'medical_program.id' => ['required', 'uuid'],
            'medical_program.name' => ['required', 'string'],
            'medical_program.funding_source' => ['required', 'string'],
            'medical_program.mr_blank_type' => ['required', 'string'],
            'medication_info' => ['required', 'array'],
            'medication_info.medication_id' => ['required', 'uuid'],
            'medication_info.medication_name' => ['required', 'string'],
            'medication_info.form' => ['required', 'string'],
            'medication_info.medication_qty' => ['required', 'numeric'],
            'medication_info.medication_remaining_qty' => ['nullable', 'numeric'],
        ];
    }

    /**
     * {@inheritDoc}
     * The medications of the programs are taken from the documented example, since their schema is not documented.
     */
    protected function programRules(): array
    {
        return [
            ...parent::programRules(),
            'programs.*.participants' => ['present', 'array', 'list'],
            'programs.*.participants.*.id' => ['required', 'uuid'],
            'programs.*.participants.*.medication_id' => ['required', 'uuid'],
            'programs.*.participants.*.medication_name' => ['required', 'string'],
            'programs.*.participants.*.package_min_qty' => ['nullable', 'numeric'],
            'programs.*.participants.*.package_qty' => ['nullable', 'numeric'],
            'programs.*.participants.*.reimbursement_amount' => ['nullable', 'numeric'],
            'programs.*.participants.*.estimated_payment_amount' => ['nullable', 'numeric'],
        ];
    }

    protected function validateDetails(EHealthResponse $response): array
    {
        $data = $this->replaceEHealthPropNames($response->getData());
        $toValidate = isset($data[0]) && is_array($data[0]) ? $data[0] : $data;

        $validator = Validator::make($toValidate, [
            'uuid' => 'required|string',
            'status' => 'required|string',
            'request_number' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'MedicationRequest details validation failed: ' . implode(', ', $validator->errors()->all())
            );
            throw new ValidationException($validator);
        }

        return $data;
    }

    protected function validateMany(EHealthResponse $response): array
    {
        $transformedData = [];
        $items = $response->getData();
        if (isset($items['data']) && is_array($items['data'])) {
            $items = $items['data'];
        }
        if (is_array($items)) {
            foreach ($items as $item) {
                if (is_array($item)) {
                    $transformedData[] = $this->replaceEHealthPropNames($item);
                }
            }
        }

        $validator = Validator::make($transformedData, [
            '*' => 'array',
            '*.uuid' => 'required|string',
            '*.status' => 'required|string',
            '*.request_number' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'MedicationRequest many validation failed: ' . implode(', ', $validator->errors()->all())
            );
            throw new ValidationException($validator);
        }

        return $response->getData();
    }
}
