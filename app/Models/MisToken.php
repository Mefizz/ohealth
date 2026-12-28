<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Eloquence\Behaviours\HasCamelCasing;
use Illuminate\Database\Eloquent\Model;

/**
 * eHealth OAuth token of the MIS client, one record per MIS ID.
 */
class MisToken extends Model
{
    use HasCamelCasing;

    /**
     * Final share of the access token lifetime in which the token is renewed.
     */
    protected const float RENEWAL_WINDOW = 0.1;

    /**
     * Days before the refresh token expiry in which a new sign-in of the MIS user is requested.
     */
    protected const int REAUTHORIZATION_DAYS = 30;

    protected $fillable = [
        'mis_id',
        'access_token',
        'refresh_token',
        'scope',
        'authorized_at',
        'refresh_issued_at',
        'issued_at',
        'expires_at'
    ];

    protected $hidden = [
        'access_token',
        'refresh_token'
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'authorized_at' => 'immutable_datetime',
        'refresh_issued_at' => 'immutable_datetime',
        'issued_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime'
    ];

    /**
     * Determine whether the access token has expired.
     */
    public function isExpired(): bool
    {
        return $this->expiresAt->isPast();
    }

    /**
     * Determine whether the access token has expired or entered its renewal window.
     */
    public function isRenewalDue(): bool
    {
        $lifetime = $this->issuedAt->diffInSeconds($this->expiresAt);

        return $this->expiresAt->subSeconds((int) ($lifetime * self::RENEWAL_WINDOW))->isPast();
    }

    /**
     * Get the expected expiry of the refresh token: its issue time plus the lifetime configured for the eHealth clients.
     *
     * @return CarbonImmutable
     */
    public function refreshExpiresAt(): CarbonImmutable
    {
        return $this->refreshIssuedAt->addSeconds(config('ehealth.api.mis_refresh_token_lifetime'));
    }

    /**
     * Determine whether the MIS user has to sign in again because the refresh token is about to expire.
     *
     * @return bool
     */
    public function isReauthorizationDue(): bool
    {
        return $this->refreshExpiresAt()->subDays(self::REAUTHORIZATION_DAYS)->isPast();
    }
}
