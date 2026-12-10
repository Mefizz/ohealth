<?php

declare(strict_types=1);

namespace App\Classes\eHealth;

use App\Exceptions\EHealth\EHealthRateLimitedException;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use RuntimeException;

/**
 * Shared rolling request counts of eHealth endpoint groups.
 * URL, token and limit selection belong to the HTTP client.
 */
class EHealthRateLimiter extends RateLimiter
{
    protected const int LOCK_SECONDS = 5;

    protected const int LOCK_WAIT_SECONDS = 1;

    /**
     * Retry-After deadlines also kept in this process when the shared cache lock is busy.
     *
     * @var array<string, int>
     */
    protected array $localCooldowns = [];

    /**
     * Counts one request before it is sent, or asks the caller to wait without sending it.
     * For example, reserve($key, [60 => 9, 3600 => 99]) allows 9 requests in the preceding minute
     * and 99 requests in the preceding hour with this key.
     *
     * @param  string  $key  Key built from the API host, endpoint group and a hash of the token
     * @param  array<int, int>  $limits  Maximum requests keyed by window seconds
     * @return void
     * @throws EHealthRateLimitedException when a limit, Retry-After or a busy cache lock requires waiting
     */
    public function reserve(string $key, array $limits): void
    {
        $localDelay = ($this->localCooldowns[$key] ?? 0) - $this->currentTime();

        if ($localDelay > 0) {
            throw new EHealthRateLimitedException($localDelay);
        }

        try {
            $delay = $this->cache->lock($key . ':lock', static::LOCK_SECONDS)->block(
                static::LOCK_WAIT_SECONDS,
                fn (): int => $this->recordRequest($key, $this->normalizeLimits($limits), true),
            );
        } catch (LockTimeoutException) {
            throw new EHealthRateLimitedException(static::LOCK_WAIT_SECONDS);
        }

        if ($delay > 0) {
            throw new EHealthRateLimitedException($delay);
        }
    }

    /**
     * Counts one request that is sent regardless of the remaining quota, such as a user action.
     * The request still reduces the quota available to background requests with the same key.
     * A busy cache lock leaves the request uncounted instead of delaying the user.
     *
     * @param  string  $key  Key built from the API host, endpoint group and a hash of the token
     * @param  array<int, int>  $limits  Maximum requests keyed by window seconds
     * @return void
     */
    public function record(string $key, array $limits): void
    {
        try {
            $this->cache->lock($key . ':lock', static::LOCK_SECONDS)->block(
                static::LOCK_WAIT_SECONDS,
                fn (): int => $this->recordRequest($key, $this->normalizeLimits($limits), false),
            );
        } catch (LockTimeoutException|RuntimeException) {
            return;
        }
    }

    /**
     * Pauses requests with this key for the server Retry-After duration.
     * For example, cooldown($key, 90) blocks this token and group for 90 seconds.
     * A later 20-second response does not shorten an already recorded 90-second wait.
     *
     * @param  string  $key
     * @param  int  $seconds
     * @return void
     * @throws LockTimeoutException when the pause could not be saved; callers keep the original HTTP 429
     */
    public function cooldown(string $key, int $seconds): void
    {
        $now = $this->currentTime();
        $this->localCooldowns = array_filter($this->localCooldowns, static fn (int $until): bool => $until > $now);
        $this->localCooldowns[$key] = max($this->localCooldowns[$key] ?? 0, $now + max(1, $seconds));

        $this->cache->lock($key . ':lock', static::LOCK_SECONDS)->block(static::LOCK_WAIT_SECONDS, function () use ($key, $seconds): void {
            $cooldownKey = $key . ':cooldown';

            if ($this->availableIn($cooldownKey) < max(1, $seconds)) {
                $this->clear($cooldownKey);
                $this->hit($cooldownKey, max(1, $seconds));
            }
        });
    }

    /**
     * Removes expired request times under the lock and counts this request when it is allowed or not enforced.
     * Each request expires separately, so calls near a window boundary cannot produce two full bursts.
     * Timestamps use whole seconds; the extra second avoids admitting a request fractionally early.
     *
     * @param  string  $key
     * @param  array<int, int>  $limits  Maximum requests keyed by window seconds
     * @param  bool  $enforce  Whether the limits and the server cooldown may refuse the request
     * @return int 0 when the request was counted, otherwise the seconds the caller must wait
     * @throws RuntimeException when the shared cache does not store the request time
     */
    protected function recordRequest(string $key, array $limits, bool $enforce): int
    {
        if ($enforce) {
            $cooldown = $this->availableIn($key . ':cooldown');

            if ($cooldown > 0) {
                return $cooldown;
            }
        }

        $now = $this->currentTime();
        $longestWindow = max(array_keys($limits));
        $requests = array_values(array_filter(
            $this->cache->get($key . ':requests', []),
            static fn (int $at): bool => $at >= $now - $longestWindow,
        ));
        sort($requests);

        if ($enforce) {
            $delay = 0;

            foreach ($limits as $windowSeconds => $maxRequests) {
                $inWindow = array_values(array_filter($requests, static fn (int $at): bool => $at >= $now - $windowSeconds));

                if (count($inWindow) >= $maxRequests) {
                    $delay = max($delay, $inWindow[count($inWindow) - $maxRequests] + $windowSeconds + 1 - $now);
                }
            }

            if ($delay > 0) {
                return $delay;
            }
        }

        $requests[] = $now;

        if (!$this->cache->put($key . ':requests', $requests, $longestWindow + 1)) {
            throw new RuntimeException('Could not record the eHealth request count in the shared cache.');
        }

        return 0;
    }

    /**
     * Keeps positive windows and allows at least one request in each of them.
     *
     * @param  array<int, int>  $limits  Maximum requests keyed by window seconds
     * @return array<int, int>
     */
    protected function normalizeLimits(array $limits): array
    {
        $normalized = [];

        foreach ($limits as $windowSeconds => $maxRequests) {
            $normalized[max(1, (int) $windowSeconds)] = max(1, (int) $maxRequests);
        }

        return $normalized === [] ? [60 => 1] : $normalized;
    }
}
