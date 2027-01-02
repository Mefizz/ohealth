<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\MisToken;
use Carbon\CarbonImmutable;

class MisTokenRepository
{
    /**
     * Find the stored token of the MIS client.
     *
     * @param  string  $misId  MIS client ID in eHealth.
     * @return MisToken|null
     */
    public function findByMisId(string $misId): ?MisToken
    {
        return MisToken::where('mis_id', $misId)->first();
    }

    /**
     * Save the token issued for an authorization code, replacing the stored token of the MIS client.
     *
     * @param  string  $misId  MIS client ID in eHealth.
     * @param  array{value: string, expires_at: int, details: array{scope: string, refresh_token: string}}  $validated
     * @return MisToken
     */
    public function saveAuthorized(string $misId, array $validated): MisToken
    {
        return MisToken::updateOrCreate(['mis_id' => $misId], [
            ...$this->accessTokenAttributes($validated),
            'refresh_token' => $validated['details']['refresh_token'],
            'refresh_issued_at' => CarbonImmutable::now(),
            'authorized_at' => CarbonImmutable::now()
        ]);
    }

    /**
     * Save the renewed access token. The stored refresh token is kept when the response has no new one.
     *
     * @param  MisToken  $token
     * @param  array{value: string, expires_at: int, details: array{scope: string, refresh_token?: string|null}}  $validated
     * @return MisToken
     */
    public function saveRenewed(MisToken $token, array $validated): MisToken
    {
        $refreshToken = $validated['details']['refresh_token'] ?? $token->refreshToken;

        $token->fill([
            ...$this->accessTokenAttributes($validated),
            'refresh_token' => $refreshToken,
            'refresh_issued_at' => $refreshToken === $token->refreshToken ? $token->refreshIssuedAt : CarbonImmutable::now()
        ])->save();

        return $token;
    }

    /**
     * Get the attributes shared by an issued and a renewed access token.
     *
     * @param  array{value: string, expires_at: int, details: array{scope: string}}  $validated
     * @return array<string, mixed>
     */
    protected function accessTokenAttributes(array $validated): array
    {
        return [
            'access_token' => $validated['value'],
            'scope' => $validated['details']['scope'],
            'issued_at' => CarbonImmutable::now(),
            'expires_at' => CarbonImmutable::createFromTimestamp($validated['expires_at'], config('app.timezone'))
        ];
    }
}
