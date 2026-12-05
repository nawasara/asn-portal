<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Support\KisaraAppDevice;
use Psr\Log\LoggerInterface;

/**
 * Daily prune of push devices not seen for the stale window (35 days): a
 * phone that has not opened the app that long has passed the app's offline
 * idle limit, and may have changed hands, so it stops receiving notices.
 * Rows are deleted, not marked revoked: the app registers again on its next
 * sign-in. Deletes in batches (same shape as KnownLoginCleanup); logs one
 * summary with the count, never tokens or subs.
 */
class DeviceCleanup
{
    public const BATCH = 1000;

    /** @return int rows deleted */
    public function run(): int
    {
        $days = KisaraAppDevice::staleDays(config('nawasara-asn-portal.kisara_app.devices.stale_days'));
        $cutoff = now()->subDays($days);

        return self::prune(
            Log::channel(),
            $days,
            self::BATCH,
            fn (int $limit) => Device::query()
                ->where('last_seen_at', '<', $cutoff)
                ->orderBy('last_seen_at')
                ->limit($limit)
                ->pluck('id')
                ->all(),
            fn (array $ids) => Device::whereIn('id', $ids)->delete(),
        );
    }

    /**
     * The loop and its log lines, without the database.
     *
     * @param  callable(int): list<int>  $nextBatch  ids of up to $batch stale rows
     * @param  callable(list<int>): int  $delete  rows deleted
     */
    public static function prune(LoggerInterface $log, int $days, int $batch, callable $nextBatch, callable $delete): int
    {
        $started = microtime(true);
        $log->info('kisara_app.devices.cleanup.started', ['stale_days' => $days]);
        $removed = 0;

        try {
            do {
                $ids = $nextBatch($batch);
                if ($ids === []) {
                    break;
                }

                $removed += $delete($ids);
            } while (count($ids) === $batch);
        } catch (\Throwable $e) {
            $log->error('kisara_app.devices.cleanup.failed', [
                'stale_days' => $days,
                'removed' => $removed,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $e::class,
            ]);

            throw $e;
        }

        $log->info('kisara_app.devices.cleanup.completed', [
            'removed' => $removed,
            'stale_days' => $days,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return $removed;
    }
}
