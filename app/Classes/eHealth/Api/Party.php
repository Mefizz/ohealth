<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationDetails;
use App\Classes\eHealth\Api\Responses\Collections\PartyVerificationGetMany;
use App\Enums\Party\VerificationDirection;
use App\Enums\Party\VerificationStatus;
use App\Exceptions\EHealth\EHealthConnectionException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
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
        $this->setDefaultPageSize();

        $mergedQuery = array_merge(
            $this->options['query'] ?? [],
            $filters,
            ['page' => $page]
        );

        return $this->get(self::URL . '/verifications', $mergedQuery);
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
     * Validates the verification of one party returned by get by id and update.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return PartyVerificationDetails
     * @throws ValidationException
     */
    protected function validateDetails(EHealthResponse $response): PartyVerificationDetails
    {
        return new PartyVerificationDetails($this->validateVerification($response->getData(), 'present'));
    }

    /**
     * Validates the list of party verifications. Each item is validated as the verification of one party
     * with its party id, and registry blocks are optional in a list item.
     *
     * @param  EHealthResponse  $response  The response from the eHealth API.
     * @return PartyVerificationGetMany
     * @throws ValidationException
     */
    protected function validateMany(EHealthResponse $response): PartyVerificationGetMany
    {
        return new PartyVerificationGetMany(array_map(
            fn (mixed $item): array => $this->validateVerification(is_array($item) ? $item : [], 'sometimes', true),
            $response->getData()
        ));
    }

    /**
     * Validates the verification of one party.
     *
     * @param  array  $verification  Verification data of one party
     * @param  string  $presence  Presence rule of each registry block
     * @param  bool  $isListItem  Whether the party id is required, as in a list item
     * @return array
     * @throws ValidationException
     */
    protected function validateVerification(array $verification, string $presence, bool $isListItem = false): array
    {
        $rules = [
            'verification_status' => ['required', Rule::enum(VerificationStatus::class)],
            'details' => [$isListItem ? 'nullable' : 'required', 'array'],
            ...$this->verificationDetailsRules('details', $presence),
        ];

        if ($isListItem) {
            $rules['party_id'] = ['required', 'uuid'];
        }

        $validator = Validator::make($verification, $rules);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Party verification validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    /**
     * Validation rules of the verification result of each registry.
     *
     * @param  string  $prefix  Path of the details object
     * @param  string  $presence  Presence rule of each registry block
     * @return array<string, array>
     */
    protected function verificationDetailsRules(string $prefix, string $presence): array
    {
        $extraFields = [
            VerificationDirection::DRFO->value => ['result' => ['nullable', 'numeric']],
            VerificationDirection::DRACS_DEATH->value => ['verification_comment' => ['nullable', 'string']],
            VerificationDirection::MVS_PASSPORT->value => ['status' => ['nullable', 'numeric']],
            VerificationDirection::DMS_PASSPORT->value => ['status' => ['nullable', 'numeric']],
            VerificationDirection::DRACS_NAME_CHANGE->value => ['verification_comment' => ['nullable', 'string']],
        ];

        $rules = [];

        foreach ($extraFields as $source => $fields) {
            $rules["$prefix.$source"] = [$presence, 'array'];
            $rules["$prefix.$source.verification_status"] = [
                "required_with:$prefix.$source",
                Rule::enum(VerificationStatus::class)
            ];
            $rules["$prefix.$source.verification_reason"] = ["required_with:$prefix.$source", 'string'];

            foreach ($fields as $field => $fieldRules) {
                $rules["$prefix.$source.$field"] = $fieldRules;
            }
        }

        return $rules;
    }
}
