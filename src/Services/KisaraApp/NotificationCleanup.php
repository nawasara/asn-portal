<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Notification;

/**
 * Daily retention prune of the Kisara Mobile inbox. Deletes in batches so no
 * single statement or transaction holds locks across a large range.
 */
class NotificationCleanup
{
    public const BATCH = 1000;

    /** @return int rows deleted */
    public function run(): int
    {
        $days = Notification::retentionDays();
        $started = microtime(true);
        Log::info('kisara_app.notifications.cleanup.started', ['retention_days' => $days]);

        try {
            $cutoff = now()->subDays($days);
            $removed = 0;

            do {
                $ids = DB::table('nawasara_kisara_app_notifications')
                    ->where('created_at', '<', $cutoff)
                    ->orderBy('created_at')
                    ->limit(self::BATCH)
                    ->pluck('id');

                if ($ids->isEmpty()) {
                    break;
                }

                $removed += DB::table('nawasara_kisara_app_notifications')->whereIn('id', $ids)->delete();
            } while ($ids->count() === self::BATCH);
        } catch (\Throwable $e) {
            Log::error('kisara_app.notifications.cleanup.failed', [
                'retention_days' => $days,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        Log::info('kisara_app.notifications.cleanup.completed', [
            'removed' => $removed,
            'retention_days' => $days,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return $removed;
    }
}
