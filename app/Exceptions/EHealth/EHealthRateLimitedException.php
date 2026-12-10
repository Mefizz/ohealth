<?php

declare(strict_types=1);

namespace App\Exceptions\EHealth;

use Illuminate\Support\Facades\Session;

/** Local capacity wait; no HTTP request was sent and no server response exists. */
class EHealthRateLimitedException extends EHealthException
{
    /**
     * @param  int  $delaySeconds  Seconds until the quota allows the request
     */
    public function __construct(protected readonly int $delaySeconds)
    {
        parent::__construct(__('errors.ehealth.messages.too_many_requests'), 429);
    }

    /**
     * Seconds to wait before the request may be sent.
     *
     * @return int
     */
    public function retryAfter(): int
    {
        return max(1, $this->delaySeconds);
    }

    /**
     * Flashes the existing too-many-requests message.
     *
     * @param  string  $logMessage
     * @param  string|null  $flashMessage
     * @return void
     */
    public function handle(string $logMessage, ?string $flashMessage = null): void
    {
        Session::flash('error', $flashMessage ?? $this->getMessage());
    }
}
