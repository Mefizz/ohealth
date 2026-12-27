<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealth;
use App\Classes\eHealth\Exceptions\ApiException;

/**
 * Legacy static-API shim for MedicationRequest.
 *
 * Delegates every call to the modern instance-based
 * App\Classes\eHealth\Api\Patient\MedicationRequest via EHealth::medicationRequest().
 * This allows MedicationRequestLifecycleService to keep its current static-style call
 * surface while the underlying HTTP transport uses the correct new client.
 */
class MedicationRequest
{
    /**
     * PreQualify Medication Request (API-005-044-0001).
     *
     * @param  array  $payload
     * @return array
     * @throws ApiException
     */
    public static function preQualify(array $payload): array
    {
        return EHealth::medicationRequestRequest()->prequalify($payload)->validate()->toBase()->toArray();
    }

    /**
     * Create Medication Request (draft) (API-005-044-0002).
     *
     * @param  array  $payload
     * @return array
     * @throws ApiException
     */
    public static function createMedicationRequest(array $payload): array
    {
        return EHealth::medicationRequestRequest()->create($payload)->validate()->toArray();
    }

    /**
     * Sign Medication Request (API-005-044-0006).
     *
     * @param  string  $id
     * @param  array  $payload
     * @return array
     * @throws ApiException
     */
    public static function signMedicationRequest(string $id, array $payload): array
    {
        return EHealth::medicationRequestRequest()->sign($id, $payload)->validate()->toArray();
    }

    /**
     * Reject Medication Request (ACTIVE) (API-005-043-0006).
     *
     * @param  string  $id
     * @param  array  $payload
     * @return array
     * @throws ApiException
     */
    public static function rejectMedicationRequest(string $id, array $payload): array
    {
        return EHealth::medicationRequest()->reject($id, [
            'signed_medication_reject' => $payload['signed_content'] ?? '',
            'signed_content_encoding' => 'base64',
        ])->validate()->toArray();
    }

    /**
     * Reject un-signed Medication Request (NEW) (API-005-044-0007).
     *
     * @param  string  $id
     * @param  array  $payload
     * @return array
     * @throws ApiException
     */
    public static function rejectUnsignedMedicationRequest(string $id, array $payload): array
    {
        return EHealth::medicationRequestRequest()->reject($id)->validate()->toArray();
    }

    /**
     * Get a Medication Request by ID (API-005-043-0002).
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     * @throws ApiException
     */
    public static function getById(string $patientId, string $id, array $query = []): array
    {
        return EHealth::medicationRequest()->getById($patientId, $id)->validate()->toArray();
    }

    /**
     * Get Medication Requests by search parameters (API-005-043-0001).
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return array
     * @throws ApiException
     */
    public static function getBySearchParams(string $patientId, array $query = []): array
    {
        return EHealth::medicationRequest()->getBySearchParams($patientId, $query)->validate()->toBase()->toArray();
    }

    /**
     * Get Medication Request Requests by search parameters (API-005-044-0003).
     *
     * @param  string  $patientId
     * @param  array  $query
     * @return array
     * @throws ApiException
     */
    public static function getRequestsBySearchParams(string $patientId, array $query = []): array
    {
        return EHealth::medicationRequestRequest()->getBySearchParams($patientId, $query)->validate()->toBase()->toArray();
    }

    /**
     * Resend SMS code for active Medication Request.
     */
    public static function resendSms(string $patientId, string $id): array
    {
        return EHealth::medicationRequest()->resendSms($id)->validate()->toArray();
    }

    /**
     * Get Medication Requests in Care Plan context.
     */
    public static function getByCarePlan(string $carePlanId, array $query = []): array
    {
        return EHealth::medicationRequest()->getByCarePlan($carePlanId, $query)->validate()->toBase()->toArray();
    }

    /**
     * Get Medication Request details (dispenses/redemptions).
     */
    public static function getDetails(string $patientId, string $id, array $query = []): array
    {
        return EHealth::medicationDispense()->getByMedicationRequest($patientId, $id, $query)->validate()->toBase()->toArray();
    }

    /**
     * Get Medication Request printout form.
     */
    public static function getPrintoutForm(string $patientId, string $id): array
    {
        return EHealth::medicationRequest()->getPrintoutForm($patientId, $id)->validate();
    }

    /**
     * Block Medication Request.
     */
    public static function block(string $patientId, string $id, array $payload = []): array
    {
        return EHealth::medicationRequest()->block($id, $payload)->validate()->toArray();
    }

    /**
     * Unblock Medication Request.
     */
    public static function unblock(string $patientId, string $id, array $payload = []): array
    {
        return EHealth::medicationRequest()->unblock($id, $payload)->validate()->toArray();
    }
}
