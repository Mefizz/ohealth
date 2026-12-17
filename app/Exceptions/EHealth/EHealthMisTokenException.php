<?php

declare(strict_types=1);

namespace App\Exceptions\EHealth;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Throwable;

/**
 * Raised when a request cannot be sent on behalf of the MIS client.
 */
class EHealthMisTokenException extends EHealthException
{
    public const string API_KEY_MISSING = 'api_key_missing';

    public const string TOKEN_MISSING = 'token_missing';

    public const string TOKEN_REJECTED = 'token_rejected';

    /**
     * @param  string  $type  One of the class constants.
     * @param  Throwable|null  $previous
     */
    public function __construct(public readonly string $type, ?Throwable $previous = null)
    {
        parent::__construct($this->messageFor($type), 0, $previous);
    }

    /**
     * @inheritDoc
     */
    public function handle(string $logMessage, ?string $flashMessage = null): void
    {
        Log::channel('e_health_errors')->error($logMessage, [
            'type' => $this->type,
            'error' => $this->getPrevious()?->getMessage(),
        ]);

        Session::flash('error', $flashMessage ?? $this->getMessage());
    }

    /**
     * Get the translated message of the error type.
     */
    protected function messageFor(string $type): string
    {
        return match ($type) {
            self::API_KEY_MISSING => __('errors.ehealth.messages.mis_api_key_missing'),
            self::TOKEN_MISSING => __('errors.ehealth.messages.mis_token_missing'),
            default => __('errors.ehealth.messages.mis_token_rejected'),
        };
    }
}
