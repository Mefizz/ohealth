<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\Api\Responses\Collections\MedicationDispenseDetails;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\Medication\MedicationDispenseStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MedicationDispense extends PatientApiBase
{
    /**
     * Endpoint of the medication dispenses of a pharmacy.
     */
    protected const string PHARMACY_URL = '/api/pharmacy/medication_dispenses';

    /**
     * Create a medication dispense.
     *
     * @param  array{medication_dispense: array}  $payload
     * @param  string  $code  Confirmation code from the SMS sent to the patient
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function create(array $payload, string $code): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));
        $this->withQueryParameters(['code' => $code]);

        return $this->post(self::PHARMACY_URL, $payload);
    }

    /**
     * Process a medication dispense with its signed content.
     *
     * @param  string  $id
     * @param  array{signed_medication_dispense: string, signed_content_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function process(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::PHARMACY_URL . "/$id/actions/process", $payload);
    }

    /**
     * Validate the medication dispense, which eHealth returns after it is created and after it is processed.
     *
     * @param  EHealthResponse  $response
     * @return MedicationDispenseDetails
     * @throws ValidationException
     */
    protected function validateResponse(EHealthResponse $response): MedicationDispenseDetails
    {
        $validator = Validator::make($response->getData(), $this->validationRules());

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'Medication dispense validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return new MedicationDispenseDetails($validator->validate());
    }

    /**
     * List of validation rules for the medication dispense.
     *
     * @return array
     */
    protected function validationRules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'status' => ['required', Rule::enum(MedicationDispenseStatus::class)],
            'dispensed_at' => ['required', 'date'],
            'dispensed_by' => ['nullable', 'string'],
            'payment_id' => ['nullable', 'string'],
            'payment_amount' => ['nullable', 'numeric'],
            'note' => ['nullable', 'string'],
            'inserted_at' => ['required', 'date'],
            'inserted_by' => ['required', 'uuid'],
            'updated_at' => ['required', 'date'],
            'updated_by' => ['required', 'uuid'],
            'medication_request' => ['required', 'array'],
            'medication_request.id' => ['required', 'uuid'],
            'medication_request.status' => ['required', 'string'],
            'medication_request.request_number' => ['nullable', 'string'],
            'legal_entity' => ['required', 'array'],
            'legal_entity.id' => ['required', 'uuid'],
            'legal_entity.name' => ['required', 'string'],
            'division' => ['required', 'array'],
            'division.id' => ['required', 'uuid'],
            'division.name' => ['required', 'string'],
            'medical_program' => ['required', 'array'],
            'medical_program.id' => ['required', 'uuid'],
            'medical_program.name' => ['required', 'string'],
            'details' => ['required', 'array', 'list'],
            'details.*.medication' => ['required', 'array'],
            'details.*.medication.name' => ['required', 'string'],
            'details.*.program_medication_id' => ['nullable', 'uuid'],
            'details.*.medication_qty' => ['required', 'numeric'],
            'details.*.sell_price' => ['nullable', 'numeric'],
            'details.*.sell_amount' => ['nullable', 'numeric'],
            'details.*.discount_amount' => ['nullable', 'numeric'],
            'details.*.reimbursement_amount' => ['required', 'numeric'],
        ];
    }
}
