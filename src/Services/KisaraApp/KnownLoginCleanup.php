<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Daily prune of sign-in combinations not seen within the window (90 days),
 * so they count as new again. Deletes in batches so no statement holds
 * locks across a large range (same shape as NotificationCleanup).
 */
class KnownLoginCleanup
{
    public const BATCH = 1000;

    private const TABLE = 'nawasara_kisara_app_known_logins';

    /** @return int rows deleted */
    public function run(): int
    {
        $days = max(1, (int) config('nawasara-asn-portal.kisara_app.new_login.window_days', 90));
        $started = microtime(true);
        Log::info('kisara_app.known_logins.cleanup.started', ['window_days' => $days]);

        try {
            $cutoff = now()->subDays($days);
            $removed = 0;

            do {
                $ids = DB::table(self::TABLE)
                    ->where('last_seen_at', '<', $cutoff)
                    ->orderBy('last_seen_at')
                    ->limit(self::BATCH)
                    ->pluck('id');

                if ($ids->isEmpty()) {
                    break;
                }

                $removed += DB::table(self::TABLE)->whereIn('id', $ids)->delete();
            } while ($ids->count() === self::BATCH);
        } catch (\Throwable $e) {
            Log::error('kisara_app.known_logins.cleanup.failed', [
                'window_days' => $days,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        Log::info('kisara_app.known_logins.cleanup.completed', [
            'removed' => $removed,
            'window_days' => $days,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return $removed;
    }
}
