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

/**
 * Prescriptions, which eHealth creates once a medication request request is signed.
 */
class MedicationRequest extends PrescriptionApiBase
{
    protected const string PRESCRIPTION_URL = '/api/medication_requests';

    protected const string PHARMACY_URL = '/api/pharmacy/medication_requests';

    /**
     * Get a medication request of the patient by its ID.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getById(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::PERSON_URL . "/$patientId/medication_requests/$id");
    }

    /**
     * Get a page of the medication requests of the patient.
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

        return $this->get(
            self::PERSON_URL . "/$patientId/medication_requests",
            array_merge($this->options['query'], $query),
        );
    }

    /**
     * Get a page of the medication requests based on the care plan.
     *
     * @param  string  $carePlanId
     * @param  array  $query
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getByCarePlan(string $carePlanId, array $query = []): PromiseInterface|EHealthResponse
    {
        $this->setDefaultPageSize();
        $this->setValidator($this->validateMany(...));

        return $this->get(
            self::CARE_PLAN_URL . "/$carePlanId/medication_requests",
            array_merge($this->options['query'], $query),
        );
    }

    /**
     * Get a medication request the composition refers to.
     *
     * @param  string  $patientId
     * @param  string  $compositionId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getInCompositionContext(string $patientId, string $compositionId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::PERSON_URL . "/$patientId/compositions/$compositionId/medication_requests/$id");
    }

    /**
     * Reject a medication request. The signed content is the medication request as eHealth keeps it
     * with the reject reason added.
     *
     * @param  string  $id
     * @param  array{signed_medication_reject: string, signed_content_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function reject(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::PRESCRIPTION_URL . "/$id/actions/reject", $payload);
    }

    /**
     * Send the patient the SMS about an active medication request again.
     *
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function resendSms(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::PRESCRIPTION_URL . "/$id/actions/resend");
    }

    /**
     * Block an active medication request.
     *
     * @param  string  $id
     * @param  array{block_reason_code: string, block_reason?: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function block(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::PRESCRIPTION_URL . "/$id/actions/block", $payload);
    }

    /**
     * Unblock a blocked medication request.
     *
     * @param  string  $id
     * @param  array{block_reason_code: string, block_reason?: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function unblock(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::PRESCRIPTION_URL . "/$id/actions/unblock", $payload);
    }

    /**
     * Get the memo for the patient about a medication request.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getPrintoutForm(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrintoutForm(...));

        return $this->get(self::PERSON_URL . "/$patientId/medication_requests/$id/printout_form");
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

        return $this->post(self::PRESCRIPTION_URL . "/$id/actions/qualify", $payload);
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

        return $this->get(self::PHARMACY_URL, $query);
    }

    /**
     * Get a medication request by its ID as a pharmacy user.
     *
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getByIdByPharmacy(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePharmacyResponse(...));

        return $this->get(self::PHARMACY_URL . "/$id");
    }

    /**
     * Block a medication request as a pharmacy user.
     *
     * @param  string  $id
     * @param  array{block_reason_code: string, block_reason?: string, blocked_to?: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function blockByPharmacy(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePharmacyResponse(...));

        return $this->patch(self::PHARMACY_URL . "/$id/actions/block", $payload);
    }

    /**
     * Unblock a medication request as a pharmacy user.
     *
     * @param  string  $id
     * @param  array{block_reason_code: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function unblockByPharmacy(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePharmacyResponse(...));

        return $this->patch(self::PHARMACY_URL . "/$id/actions/unblock", $payload);
    }

    /**
     * Reject a medication request as a pharmacy user. The signed content is the medication request
     * with the reject reason added.
     *
     * @param  string  $id
     * @param  array{signed_medication_reject: string, signed_content_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function rejectByPharmacy(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePharmacyResponse(...));

        return $this->patch(self::PHARMACY_URL . "/$id/actions/reject", $payload);
    }

    /**
     * Validate the memo for the patient.
     *
     * @param  EHealthResponse  $response
     * @return array{id: string, printout_form: string}
     * @throws ValidationException
     */
    protected function validatePrintoutForm(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'id' => ['required', 'uuid'],
            'printout_form' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Medication request printout form validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * Validate the medication request returned to a pharmacy user.
     *
     * @param  EHealthResponse  $response
     * @return MedicationRequestDetails
     * @throws ValidationException
     */
    protected function validatePharmacyResponse(EHealthResponse $response): MedicationRequestDetails
    {
        return $this->validatePharmacyMedicationRequest($response->getData());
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
}
