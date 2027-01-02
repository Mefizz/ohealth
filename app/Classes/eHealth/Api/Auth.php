<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Api;

use App\Classes\eHealth\EHealthRequest;
use App\Classes\eHealth\EHealthResponse;
use App\Exceptions\EHealth\EHealthMisTokenException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use GuzzleHttp\Promise\PromiseInterface;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Models\MisToken;
use App\Repositories\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class Auth extends EHealthRequest
{
    /**
     * Lock held while the MIS token is being renewed.
     */
    protected const string MIS_RENEWAL_LOCK = 'ehealth:mis-token:renewal';

    /**
     * Marker that postpones the next early renewal after an attempt.
     */
    protected const string MIS_RENEWAL_ATTEMPTED = 'ehealth:mis-token:renewal-attempted';

    /**
     * Minutes between early renewal attempts while the stored access token is still valid.
     */
    protected const int MIS_RENEWAL_INTERVAL = 60;

    /**
     * Prefix of the marker that stops renewal attempts with a refresh token rejected by eHealth.
     */
    protected const string MIS_REFRESH_REJECTED = 'ehealth:mis-token:refresh-rejected:';

    /**
     * Minutes without renewal attempts after eHealth rejects the refresh token.
     */
    protected const int MIS_REFRESH_REJECTED_INTERVAL = 10;

    public function login(string $email, string $password): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateAccessToken(...));

        return $this->post('auth/login', [
            'token' => [
                'grant_type' => 'password',
                'email' => $email,
                'password' => $password,
                'client_id' => config('ehealth.api.mis_id'),
                'scope' => 'app:authorize'
            ]
        ]);
    }

    public function authorize(string $accessToken, string $scopes, string $legalEntityId): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateAuthorize(...));
        $this->withToken($accessToken);

        return $this->post('oauth/apps/authorize', [
            'app' => [
                'client_id' => $legalEntityId,
                'redirect_uri' => config('ehealth.api.redirect_uri'),
                'scope' => $scopes
            ]
        ]);
    }

    /**
     * This endpoint is used to terminate users authenticated session based on a valid access token.
     * Refresh token from authenticated session will also be expired.
     *
     * @param  string  $accessToken
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * see: https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/oauth/logout
     */
    public function logout(string $accessToken): PromiseInterface|EHealthResponse
    {
        $this->withToken($accessToken);

        return $this->post('auth/logout');
    }

    /**
     * Currently access_token and refresh_token are configured to have same lifetime, so we don't expect you to refresh it.
     * In the future, you will be able to refresh access tokens to extend access_token lifetime.
     *
     * @param  string  $clientId
     * @param  string  $clientSecret
     * @param  string  $refreshToken
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     *
     * see: https://uaehealthapi.docs.apiary.io/#reference/public.-medical-service-provider-integration-layer/oauth/use-refresh-token-for-access-token-extension
     *
     */
    public function extendTokenLifetime(string $clientId, string $clientSecret, string $refreshToken): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateExtendTokenLifetime(...));

        $data = [
            'token' => [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken
            ]
        ];

        return $this->post('oauth/tokens', $data);
    }

    /**
     * Get the URL where the MIS user signs in to eHealth to obtain an authorization code for the MIS client.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/GET/sign-in
     *
     * @param  string|null  $email  Email of the MIS user.
     * @return string
     */
    public function misAuthorizationUrl(?string $email = null): string
    {
        return config('ehealth.api.auth_host') . '?' . http_build_query(array_filter([
            'client_id' => config('ehealth.api.mis_id'),
            'redirect_uri' => config('ehealth.api.mis_redirect_uri'),
            'response_type' => 'code',
            'email' => $email,
            'scope' => implode(' ', config('ehealth.api.mis_scopes'))
        ]));
    }

    /**
     * Exchange an authorization code of the MIS client for an access token and a refresh token.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/POST/oauth/tokens
     *
     * @param  string  $code
     * @return PromiseInterface|EHealthResponse Response with the validateMisToken() validator attached.
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function exchangeMisAuthorizationCode(#[SensitiveParameter] string $code): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateMisToken(...));

        return $this->postMisToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => config('ehealth.api.mis_redirect_uri'),
            'scope' => implode(' ', config('ehealth.api.mis_scopes'))
        ]);
    }

    /**
     * Request a new access token of the MIS client with its refresh token.
     *
     * @see https://docs-preprod.ehealth.gov.ua/#general-mis/tag/public-medical-service-provider-integration-layer/POST/oauth/tokens
     *
     * @param  string  $refreshToken
     * @return PromiseInterface|EHealthResponse Response with the validateRefreshedMisToken() validator attached.
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function refreshMisToken(#[SensitiveParameter] string $refreshToken): PromiseInterface|EHealthResponse
    {
        $this->setValidator($this->validateRefreshedMisToken(...));

        return $this->postMisToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken
        ]);
    }

    /**
     * Get the MIS access token, renewing the stored one when its renewal is due.
     *
     * The stored token is used until its expiry if an early renewal fails.
     * The token from the configuration is used when none is stored.
     *
     * @return string
     * @throws EHealthMisTokenException When no token is available or the expired token cannot be renewed.
     * @throws EHealthConnectionException When eHealth is unreachable while the expired token is renewed.
     */
    public function misAccessToken(): string
    {
        $token = $this->storedMisToken();

        if ($token === null) {
            return config('ehealth.api.mis_token')
                ?: throw new EHealthMisTokenException(EHealthMisTokenException::TOKEN_MISSING);
        }

        if ($token->isExpired()) {
            return $this->renewMisToken($token->accessToken);
        }

        if ($token->isRenewalDue()
            && Cache::add(self::MIS_RENEWAL_ATTEMPTED, true, now()->addMinutes(self::MIS_RENEWAL_INTERVAL))) {
            try {
                return $this->renewMisToken($token->accessToken);
            } catch (EHealthMisTokenException|EHealthConnectionException $exception) {
                Log::channel('e_health_errors')->error('Early renewal of the MIS token failed', [
                    'expires_at' => $token->expiresAt->toDateTimeString(),
                    'error' => ($exception->getPrevious() ?? $exception)->getMessage()
                ]);
            }
        }

        return $token->accessToken;
    }

    /**
     * Replace the MIS access token that has expired or was rejected by eHealth.
     *
     * Returns the stored token without a request when another process has already renewed it.
     * A refresh token rejected by eHealth is not sent again for MIS_REFRESH_REJECTED_INTERVAL minutes.
     *
     * @param  string  $usedToken  Access token to replace.
     * @return string
     * @throws EHealthMisTokenException When no token is stored or eHealth does not renew it.
     * @throws EHealthConnectionException When eHealth is unreachable.
     */
    public function renewMisToken(#[SensitiveParameter] string $usedToken): string
    {
        try {
            return Cache::lock(self::MIS_RENEWAL_LOCK, 30)->block(15, function () use ($usedToken): string {
                $token = $this->storedMisToken()
                    ?? throw new EHealthMisTokenException(EHealthMisTokenException::TOKEN_REJECTED);

                if ($token->accessToken !== $usedToken && !$token->isExpired()) {
                    return $token->accessToken;
                }

                $rejectedKey = self::MIS_REFRESH_REJECTED . hash('sha256', $token->refreshToken);

                if (Cache::has($rejectedKey)) {
                    throw new EHealthMisTokenException(EHealthMisTokenException::TOKEN_REJECTED);
                }

                try {
                    $renewed = $this->refreshMisToken($token->refreshToken)->validate();
                } catch (EHealthResponseException|EHealthValidationException $exception) {
                    if ($exception instanceof EHealthValidationException || $exception->getCode() === 401) {
                        Cache::put($rejectedKey, true, now()->addMinutes(self::MIS_REFRESH_REJECTED_INTERVAL));
                    }

                    throw $exception;
                }

                return Repository::misToken()->saveRenewed($token, $renewed)->accessToken;
            });
        } catch (EHealthResponseException|EHealthValidationException|ValidationException|LockTimeoutException $exception) {
            throw new EHealthMisTokenException(EHealthMisTokenException::TOKEN_REJECTED, $exception);
        }
    }

    /**
     * Get the stored token of the configured MIS client.
     */
    protected function storedMisToken(): ?MisToken
    {
        $misId = config('ehealth.api.mis_id');

        return empty($misId) ? null : Repository::misToken()->findByMisId($misId);
    }

    /**
     * Send a token request of the MIS client without the user token of the current session.
     *
     * @param  array<string, string>  $grant  Fields of the grant type.
     * @return PromiseInterface|EHealthResponse
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    protected function postMisToken(#[SensitiveParameter] array $grant): PromiseInterface|EHealthResponse
    {
        unset($this->options['headers']['Authorization']);

        $this->replaceHeaders(['API-key' => config('ehealth.api.mis_api_key')]);
        $this->timeout(config('ehealth.api.timeout'));

        return $this->post(config('ehealth.api.oauth.tokens'), [
            'token' => [
                'client_id' => config('ehealth.api.mis_id'),
                'client_secret' => config('ehealth.api.mis_api_key'),
                ...$grant
            ]
        ]);
    }

    /**
     * Validate the token issued for an authorization code of the MIS client.
     *
     * @param  EHealthResponse  $response
     * @return array
     * @throws ValidationException
     */
    protected function validateMisToken(EHealthResponse $response): array
    {
        return $this->validateMisTokenData($response, ['required', 'string']);
    }

    /**
     * Validate the renewed token of the MIS client. The contract does not list refresh_token in this response.
     *
     * @param  EHealthResponse  $response
     * @return array
     * @throws ValidationException
     */
    protected function validateRefreshedMisToken(EHealthResponse $response): array
    {
        return $this->validateMisTokenData($response, ['nullable', 'string']);
    }

    /**
     * Validate the token data of the MIS client.
     *
     * @param  EHealthResponse  $response
     * @param  list<string>  $refreshTokenRules
     * @return array
     * @throws ValidationException
     */
    protected function validateMisTokenData(EHealthResponse $response, array $refreshTokenRules): array
    {
        $validator = Validator::make($response->getData(), [
            'value' => ['required', 'string'],
            'user_id' => ['required', 'uuid'],
            'expires_at' => ['required', 'integer'],
            'details' => ['required', 'array'],
            'details.client_id' => ['required', 'uuid', Rule::in([config('ehealth.api.mis_id')])],
            'details.scope' => ['required', 'string'],
            'details.refresh_token' => $refreshTokenRules
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateAccessToken(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'value' => ['required', 'string'],
            'user_id' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateAuthorize(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'details' => ['required', 'array'],
            'details.app_id' => ['required', 'uuid'],
            'details.client_id' => ['required', 'uuid', Rule::exists('legal_entities', 'uuid')],
            'details.redirect_uri' => ['required', 'url'],
            'details.scope_request' => ['required', 'string'],
            'expires_at' => ['required', 'integer'],
            'id' => ['required', 'uuid'],
            'name' => ['required', 'string', Rule::in(['authorization_code'])],
            'user_id' => ['required', 'uuid'],
            'value' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }

    protected function validateExtendTokenLifetime(EHealthResponse $response): array
    {
        $validator = Validator::make($response->getData(), [
            'expires_at' => ['required', 'integer'],
            'value' => ['required', 'string'],
            'details.refresh_token' => ['required', 'string']
        ]);

        if ($validator->fails()) {
            Log::channel('e_health_errors')->error('Validation failed: ' . implode(', ', $validator->errors()->all()));
        }

        return $validator->validate();
    }
}
