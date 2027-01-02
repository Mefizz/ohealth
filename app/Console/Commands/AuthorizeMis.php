<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Classes\eHealth\EHealth;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthException;
use App\Models\MisToken;
use App\Repositories\Repository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Obtains, renews and shows the eHealth token of the MIS client. Token values are never printed.
 */
class AuthorizeMis extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ehealth:mis-token
        {--email= : Email of the MIS user to prefill on the eHealth sign-in page}
        {--refresh : Renew the stored access token with its refresh token}
        {--check : Renew the access token when it is due and report an expiring refresh token}
        {--status : Show the stored token details}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Authorize the MIS client in eHealth and store its token';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        if (!$this->hasConfiguration(['mis_id' => 'EHEALTH_MIS_ID', 'mis_api_key' => 'EHEALTH_MIS_API_KEY'])) {
            return $this->option('check') ? self::SUCCESS : self::INVALID;
        }

        if ($this->option('status')) {
            return $this->showStatus();
        }

        try {
            return match (true) {
                $this->option('check') => $this->check(),
                $this->option('refresh') => $this->refresh(),
                default => $this->authorize()
            };
        } catch (ValidationException $exception) {
            $this->components->error('Unexpected eHealth response: ' . implode(' ', $exception->validator->errors()->all()));
        } catch (EHealthException|EHealthConnectionException $exception) {
            Log::channel('e_health_errors')->error('MIS token command failed', [
                'error' => ($exception->getPrevious() ?? $exception)->getMessage()
            ]);

            $this->components->error($exception->getMessage());

            if ($exception->getPrevious() !== null) {
                $this->line($exception->getPrevious()->getMessage());
            }
        }

        return self::FAILURE;
    }

    /**
     * Store the token issued for the authorization code entered by the operator.
     *
     * @return int
     * @throws EHealthException|EHealthConnectionException|ValidationException
     */
    protected function authorize(): int
    {
        if (!$this->hasConfiguration(['mis_redirect_uri' => 'EHEALTH_MIS_REDIRECT_URI'])) {
            return self::INVALID;
        }

        $this->components->info('Open the link, sign in as the MIS user and approve the access:');
        $this->line(EHealth::auth()->misAuthorizationUrl($this->option('email')));
        $this->newLine();

        $code = $this->extractCode(trim((string) $this->ask('Paste the URL you were redirected to, or its code parameter')));

        if ($code === '') {
            $this->components->error('The authorization code is missing.');

            return self::INVALID;
        }

        $validated = EHealth::auth()->exchangeMisAuthorizationCode($code)->validate();

        $this->components->info('The MIS client is authorized.');

        return $this->showToken(Repository::misToken()->saveAuthorized(config('ehealth.api.mis_id'), $validated));
    }

    /**
     * Renew the stored access token regardless of its expiry.
     *
     * @return int
     * @throws EHealthException|EHealthConnectionException
     */
    protected function refresh(): int
    {
        $token = Repository::misToken()->findByMisId(config('ehealth.api.mis_id'));

        if ($token === null) {
            $this->components->error('No stored token. Run the command without options first.');

            return self::FAILURE;
        }

        EHealth::auth()->renewMisToken($token->accessToken);

        $this->components->info('The MIS token is renewed.');

        return $this->showToken($token->refresh());
    }

    /**
     * Renew the access token when its renewal is due and log a warning when the MIS user has to sign in again.
     * Without a stored token there is nothing to renew, so the scheduled check succeeds.
     *
     * @return int
     * @throws EHealthException|EHealthConnectionException
     */
    protected function check(): int
    {
        $token = Repository::misToken()->findByMisId(config('ehealth.api.mis_id'));

        if ($token === null) {
            $this->showStatus();

            return self::SUCCESS;
        }

        EHealth::auth()->misAccessToken();

        $token->refresh();

        if ($token->isReauthorizationDue()) {
            Log::channel('e_health_errors')->warning('The refresh token of the MIS client is about to expire, run ehealth:mis-token', [
                'refresh_expires_at' => $token->refreshExpiresAt()->toDateTimeString()
            ]);
        }

        return $this->showToken($token);
    }

    /**
     * Show the stored token details or the source used instead of it.
     *
     * @return int
     */
    protected function showStatus(): int
    {
        $token = Repository::misToken()->findByMisId(config('ehealth.api.mis_id'));

        if ($token !== null) {
            return $this->showToken($token);
        }

        $this->components->warn(
            config('ehealth.api.mis_token')
                ? 'No stored token. EHEALTH_MIS_TOKEN is used, it is not renewed automatically.'
                : 'No stored token and EHEALTH_MIS_TOKEN is empty.'
        );

        return self::FAILURE;
    }

    /**
     * Show the token dates and scopes.
     *
     * @param  MisToken  $token
     * @return int
     */
    protected function showToken(MisToken $token): int
    {
        $this->components->twoColumnDetail('Authorized at', $token->authorizedAt->toDateTimeString());
        $this->components->twoColumnDetail('Access token issued at', $token->issuedAt->toDateTimeString());
        $this->components->twoColumnDetail('Access token expires at', $token->expiresAt->toDateTimeString());
        $this->components->twoColumnDetail('Refresh token expires at (expected)', $token->refreshExpiresAt()->toDateTimeString());
        $this->components->twoColumnDetail('Scopes', $token->scope);

        $missingScopes = array_diff(config('ehealth.api.mis_scopes'), explode(' ', $token->scope));

        if ($missingScopes !== []) {
            $this->components->warn('Missing scopes: ' . implode(' ', $missingScopes));
        }

        if ($token->isReauthorizationDue()) {
            $this->components->warn('The refresh token is about to expire. Run the command without options to sign in again.');
        }

        return self::SUCCESS;
    }

    /**
     * Get the authorization code from the redirect URL, or the entered value itself when it is not a URL.
     *
     * @param  string  $answer
     * @return string
     */
    protected function extractCode(string $answer): string
    {
        if (!str_contains($answer, '://')) {
            return $answer;
        }

        parse_str((string) parse_url($answer, PHP_URL_QUERY), $query);

        return is_string($query['code'] ?? null) ? $query['code'] : '';
    }

    /**
     * Check that the eHealth settings are filled in and report the missing ones.
     *
     * @param  array<string, string>  $settings  Environment variable names by the ehealth.api configuration key.
     * @return bool
     */
    protected function hasConfiguration(array $settings): bool
    {
        $missing = array_filter($settings, fn (string $key): bool => empty(config("ehealth.api.$key")), ARRAY_FILTER_USE_KEY);

        if ($missing !== []) {
            $this->components->error('Not configured: ' . implode(', ', $missing));
        }

        return $missing === [];
    }
}
