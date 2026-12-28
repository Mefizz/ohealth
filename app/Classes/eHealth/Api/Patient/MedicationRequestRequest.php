<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api\Patient;

use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;

/**
 * Requests to issue a prescription. eHealth creates the prescription once such a request is signed.
 */
class MedicationRequestRequest extends PrescriptionApiBase
{
    protected const string REQUEST_URL = '/api/medication_request_requests';

    /**
     * Check the medical programs of a medication request request before it is created.
     *
     * @param  array{medication_request_request: array, programs: list<array{id: string}>}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function prequalify(array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validatePrograms(...));

        return $this->post(self::REQUEST_URL . '/prequalify', $payload);
    }

    /**
     * Create a medication request request, which has to be signed afterwards.
     *
     * @param  array{medication_request_request: array}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function create(array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->post(self::REQUEST_URL, $payload);
    }

    /**
     * Sign a medication request request. The signed content is the request as eHealth keeps it,
     * the response is the created prescription.
     *
     * @param  string  $id
     * @param  array{signed_medication_request_request: string, signed_content_encoding: string}  $payload
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function sign(string $id, array $payload): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::REQUEST_URL . "/$id/actions/sign", $payload);
    }

    /**
     * Reject a medication request request that is not signed yet. The request has no body.
     *
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function reject(string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->patch(self::REQUEST_URL . "/$id/actions/reject");
    }

    /**
     * Get a medication request request of the patient by its ID.
     *
     * @param  string  $patientId
     * @param  string  $id
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function getById(string $patientId, string $id): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateResponse(...));

        return $this->get(self::PERSON_URL . "/$patientId/medication_request_requests/$id");
    }

    /**
     * Get a page of the medication request requests of the patient.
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
            self::PERSON_URL . "/$patientId/medication_request_requests",
            array_merge($this->options['query'], $query),
        );
    }

    /**
     * Get a page of the medication request requests based on the care plan.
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
            self::CARE_PLAN_URL . "/$carePlanId/medication_request_requests",
            array_merge($this->options['query'], $query),
        );
    }

    /**
     * {@inheritDoc}
     * The patient is optional in the responses to the requests that create or reject the resource.
     */
    protected function participantRules(): array
    {
        return [
            ...parent::participantRules(),
            'person' => ['nullable', 'array'],
            'person.id' => ['required_with:person', 'uuid'],
        ];
    }
}
