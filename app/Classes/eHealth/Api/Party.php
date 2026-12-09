<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthConnectionException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Handles API requests related to the eHealth 'Party' and 'Party Verification' endpoints.
 */
class Party extends EHealthRequest
{
    /**
     * The base URL for the party endpoints.
     */
    protected const string URL = '/api/parties';

    /**
     * The URL of the public party search.
     */
    protected const string STATS_URL = '/api/stats/parties';

    /**
     * Get list of party verification statuses.
     *
     * Scope is limited by legal_entity_id from the OAuth token — do not pass legal_entity_id
     * (schema rejects it as an additional property).
     *
     * @param  array  $filters  Query filters allowed by the eHealth schema (e.g. pagination helpers only).
     * @param  int  $page
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException
     *
     * @see https://ehealthcoreapi9145v1.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/employees/get-party-verification-statuses-list
     */
    public function getMany(array $filters = [], int $page = 1): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMany(...));
        $this->setMapper($this->mapMany(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::URL . '/verifications', $mergedQuery);
    }

    /**
     * Maps (transforms) the validated data.
     * It now returns [party_uuid=>{full_item_object}]
     *
     * @param  array  $validatedData  The data that has passed validation.
     * @return array
     */
    protected function mapMany(array $validatedData): array
    {
        return collect($validatedData)->mapWithKeys(function ($item) {
            if (empty($item['party_id'])) {
                return [];
            }

            return [$item['party_id'] => $item];
        })->filter()->all();
    }

    /**
     * Get party verification details by party id.
     *
     * @param  string  $uuid  The UUID of the party.
     * @param  array|null  $query  Optional query parameters.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException
     *
     * @see https://ehealthcoreapi9145v1.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/employees/get-party-verification-details
     */
    public function getDetails(string $uuid, ?array $query = null): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));

        return $this->get(self::URL . '/' . $uuid . '/verification', $query);
    }

    /**
     * Sends a request to update a party's verification status.
     *
     * @param  string  $uuid  The UUID of the party to update.
     * @param  array  $data  The data for the update request.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException
     */
    public function update(string $uuid, array $data = []): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDetails(...));

        return $this->patch(self::URL . '/' . $uuid . '/verification', $data);
    }

    /**
     * Search parties: public search of parties (doctors) with their positions and healthcare services.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-portal-and-reports/GET/api/stats/parties
     *
     * @param  array  $filters  Query parameters documented for the operation, e.g. minfin_validation_status, full_name, speciality.
     * @param  int  $page  The page number to fetch.
     * @return PromiseInterface|EHealthResponse Response with the validateSearch() validator attached.
     * @throws EHealthConnectionException
     */
    public function search(array $filters, int $page = 1): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateSearch(...));
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::STATS_URL, $mergedQuery);
    }

    /**
     * Get declaration count internal: declaration counts of the given parties from the report database.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-portal-and-reports/GET/api/parties/declaration_count/{ids}
     *
     * @param  array<int, string>  $uuids  Party ids in eHealth.
     * @return PromiseInterface|EHealthResponse Response with the validateDeclarationCount() validator attached.
     * @throws EHealthConnectionException
     */
    public function getDeclarationCount(array $uuids): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateDeclarationCount(...));

        return $this->get(self::URL . '/declaration_count/' . implode(',', $uuids));
    }

    /**
     * Validates the Search parties response items.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated items.
     * @throws ValidationException
     */
    protected function validateSearch(EHealthResponse $response): array
    {
        $prefix = '*.employees.*.healthcare_services.*';

        $validator = Validator::make($response->getData(), [
            '*' => 'required|array',
            '*.id' => 'required|uuid',
            '*.first_name' => 'required|string',
            '*.last_name' => 'required|string',
            '*.second_name' => 'nullable|string',
            '*.is_available' => 'required|boolean',
            '*.minfin_validation_status' => 'required|string',
            '*.verification_status' => 'nullable|string',
            '*.working_experience' => 'nullable|numeric',
            '*.about_myself' => 'nullable|string',
            '*.educations' => 'present|array',
            '*.educations.*.country' => 'required|string',
            '*.educations.*.city' => 'required|string',
            '*.educations.*.institution_name' => 'required|string',
            '*.educations.*.issued_date' => 'nullable|date',
            '*.educations.*.diploma_number' => 'required|string',
            '*.educations.*.degree' => 'required|string',
            '*.educations.*.speciality' => 'required|string',
            '*.qualifications' => 'nullable|array',
            '*.qualifications.*.type' => 'required|string',
            '*.qualifications.*.institution_name' => 'required|string',
            '*.qualifications.*.speciality' => 'required|string',
            '*.qualifications.*.issued_date' => 'required|date',
            '*.qualifications.*.certificate_number' => 'required|string',
            '*.specialities' => 'present|array',
            '*.specialities.*.speciality' => 'required|string',
            '*.specialities.*.speciality_officio' => 'required|boolean',
            '*.specialities.*.level' => 'required|string',
            '*.specialities.*.qualification_type' => 'required|string',
            '*.specialities.*.attestation_name' => 'required|string',
            '*.specialities.*.attestation_date' => 'required|date',
            '*.specialities.*.valid_to_date' => 'nullable|date',
            '*.specialities.*.certificate_number' => 'required|string',
            '*.science_degree' => 'nullable|array',
            '*.employees' => 'present|array',
            '*.employees.*.id' => 'required|uuid',
            '*.employees.*.position' => 'required|string',
            '*.employees.*.employee_type' => 'required|string',
            '*.employees.*.healthcare_services' => 'present|array',
            $prefix . '.id' => 'required|uuid',
            $prefix . '.speciality_type' => 'required|string',
            $prefix . '.providing_condition' => 'required|string',
            $prefix . '.status' => 'required|string',
            $prefix . '.division' => 'nullable|array',
            $prefix . '.division.id' => 'required_with:' . $prefix . '.division|uuid',
            $prefix . '.division.name' => 'required_with:' . $prefix . '.division|string',
            $prefix . '.division.type' => 'required_with:' . $prefix . '.division|string|in:CLINIC,AMBULANT_CLINIC,FAP',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth party search validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * Validates the Get declaration count internal response items.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The validated items.
     * @throws ValidationException
     */
    protected function validateDeclarationCount(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            '*' => 'required|array',
            '*.id' => 'required|uuid',
            '*.declaration_count' => 'required|integer|min:0',
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error(
                'EHealth party declaration count validation failed: ' . implode(', ', $validator->errors()->all())
            );
        }

        return $validator->validate();
    }

    /**
     * Validates the response for a single party's verification details.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array
     * @throws ValidationException
     */
    protected function validateDetails(EHealthResponse $response): array
    {
        $data = $response->getData();

        $rules = [
            'verification_status' => 'required|string',
            'details' => 'required|array',

            // DRFO block
            'details.drfo' => 'present|array',
            'details.drfo.verification_status' => 'string',
            'details.drfo.verification_reason' => 'nullable|string',
            'details.drfo.result' => 'nullable|numeric',

            // DRACS Death block
            'details.dracs_death' => 'present|array',
            'details.dracs_death.verification_status' => 'string',
            'details.dracs_death.verification_reason' => 'nullable|string',
            'details.dracs_death.verification_comment' => 'nullable|string',

            // MVS Passport block
            'details.mvs_passport' => 'present|array',
            'details.mvs_passport.verification_status' => 'string',
            'details.mvs_passport.verification_reason' => 'nullable|string',
            'details.mvs_passport.status' => 'nullable|numeric',

            // DMS Passport block
            'details.dms_passport' => 'present|array',
            'details.dms_passport.verification_status' => 'string',
            'details.dms_passport.verification_reason' => 'nullable|string',
            'details.dms_passport.status' => 'nullable|numeric',

            // DRACS Name Change block
            'details.dracs_name_change' => 'present|array',
            'details.dracs_name_change.verification_status' => 'string',
            'details.dracs_name_change.verification_reason' => 'nullable|string',
            'details.dracs_name_change.verification_comment' => 'nullable|string',
        ];

        return Validator::make($data, $rules)->validated();
    }

    /**
     * Validates the response for a list of party verification statuses.
     * UPDATED: Added rules for 'details'
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return array The extracted 'data' array from the response.
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): array
    {
        $fullResponse = $response->json();

        $rules = [
            'data' => 'present|array',
            'data.*.party_id' => 'required|uuid',
            'data.*.verification_status' => 'required|string',

            'data.*.details' => 'nullable|array',
            'data.*.details.drfo' => 'nullable|array',
            'data.*.details.drfo.verification_status' => 'nullable|string',
            'data.*.details.dracs_death' => 'nullable|array',
            'data.*.details.dracs_death.verification_status' => 'nullable|string',
            'data.*.details.mvs_passport' => 'nullable|array',
            'data.*.details.mvs_passport.verification_status' => 'nullable|string',
            'data.*.details.dms_passport' => 'nullable|array',
            'data.*.details.dms_passport.verification_status' => 'nullable|string',
            'data.*.details.dracs_name_change' => 'nullable|array',
            'data.*.details.dracs_name_change.verification_status' => 'nullable|string',
        ];

        $validator = Validator::make($fullResponse, $rules);

        try {
            $validatedData = $validator->validated();

            return $validatedData['data'];

        } catch (ValidationException $e) {
            Log::error('eHealth party list validation failed.', [
                'errors' => $e->errors(),
                'data_received' => $fullResponse
            ]);
            throw $e;
        }
    }
}
