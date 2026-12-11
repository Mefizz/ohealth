<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\EHealthUserLogin;
use App\Jobs\PartyVerificationSync;
use App\Models\LegalEntity;
use App\Enums\JobStatus;
use App\Notifications\SyncNotification;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * On subsequent logins (max once per 24h per LE), queue party verification bulk list sync
 * only when token scopes include party_verification:read. Role (HR/OWNER/ADMIN) is not checked —
 * ADMIN without that scope is skipped and never calls the list API.
 */
class PartyVerificationSyncStatusOnLogin
{
    public const string SCOPE_REQUIRED = PartyVerificationSync::SCOPE_REQUIRED;

    /**
     * Cache key prefix of the mark that the bulk sync of a legal entity ran within the last day.
     */
    public const string LAST_SYNC_CACHE_KEY = 'party_verification_last_run:';

    /**
     * @throws JsonException
     */
    public function handle(EHealthUserLogin $event): void
    {
        if ($event->isFirstLogin) {
            return;
        }

        $legalEntity = $event->legalEntity;

        if (!in_array(self::SCOPE_REQUIRED, $event->scopes, true)) {
            Log::info('Party verification sync skipped: missing party_verification:read on token.', [
                'legal_entity_id' => $legalEntity->id,
                'user_id' => $event->user->id,
            ]);

            return;
        }

        if (Cache::has(self::LAST_SYNC_CACHE_KEY . $legalEntity->id)) {
            Log::info('Party verification sync skipped: Already ran today.', [
                'legal_entity_id' => $legalEntity->id,
            ]);

            return;
        }

        if (in_array(
            $legalEntity->getEntityStatus(LegalEntity::ENTITY_PARTY_VERIFICATION),
            [JobStatus::PROCESSING, JobStatus::PROCESSING->value],
            true
        )) {
            Log::info('Party verification sync skipped: already PROCESSING.', [
                'legal_entity_id' => $legalEntity->id,
            ]);

            return;
        }

        $user = $event->user;

        try {
            $token = Crypt::decryptString($event->token);
        } catch (DecryptException) {
            $token = $event->token;
        } catch (Throwable $e) {
            Log::error('Party verification listener: Token decryption failed.', ['error' => $e->getMessage()]);

            return;
        }

        try {
            Log::info('Starting party verification sync (queued).', ['user_id' => $user->id]);

            Bus::batch([new PartyVerificationSync($legalEntity, null, false, standalone: true)])
                ->name('Party Verification Status Sync')
                ->withOption('legal_entity_id', $legalEntity->id)
                ->withOption('token', Crypt::encryptString($token))
                ->withOption('user', $user)
                ->withOption('sync_entity', LegalEntity::ENTITY_PARTY_VERIFICATION)
                ->catch(function (Batch $batch, Throwable $e) use ($user) {
                    $user->notify(new SyncNotification('party_verification', 'failed'));
                    Log::error('Batch [Party Verification Status Sync] failed.', ['error' => $e->getMessage()]);
                })
                ->onQueue('sync')
                ->dispatch();

            Cache::put(self::LAST_SYNC_CACHE_KEY . $legalEntity->id, true, now()->addDay());
            $user->notify(new SyncNotification('party_verification', 'started'));
        } catch (Throwable $e) {
            Log::error('Failed to queue party verification sync on login.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
