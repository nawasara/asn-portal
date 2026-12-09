<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\LoginApproval;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Psr\Log\LoggerInterface;

/**
 * Daily upkeep of sign-in approval requests (FR-27):
 *  1. pending requests past their 120 seconds become `expired` (most are
 *     already marked when Keycloak or the app reads them; this catches the
 *     ones nobody read again),
 *  2. rows older than RETENTION_DAYS (30) are deleted in batches.
 *
 * The admin counts cover the same 30 days, so nothing needs to be kept
 * beyond the rows themselves. Logs one summary, never subs or ids.
 */
class LoginApprovalCleanup
{
    public const BATCH = 1000;

    /** @return int rows deleted */
    public function run(): int
    {
        $now = now();
        $cutoff = $now->copy()->subDays(Rules::RETENTION_DAYS);

        $expired = LoginApproval::query()
            ->where('status', Rules::PENDING)
            ->where('expires_at', '<=', $now)
            ->update(['status' => Rules::EXPIRED, 'resolved_at' => DB::raw('expires_at')]);

        return self::prune(
            Log::channel(),
            self::BATCH,
            $expired,
            fn (int $limit) => LoginApproval::query()
                ->where('created_at', '<', $cutoff)
                ->orderBy('created_at')
                ->limit($limit)
                ->pluck('id')
                ->all(),
            fn (array $ids) => LoginApproval::whereIn('id', $ids)->delete(),
        );
    }

    /**
     * The delete loop and its log lines, without the database.
     *
     * @param  int  $expired  stale pending rows marked expired before the loop (logged)
     * @param  callable(int): list<string>  $nextBatch  ids of up to $batch old rows
     * @param  callable(list<string>): int  $delete  rows deleted
     */
    public static function prune(LoggerInterface $log, int $batch, int $expired, callable $nextBatch, callable $delete): int
    {
        $started = microtime(true);
        $log->info('login_approval.cleanup.started', ['retention_days' => Rules::RETENTION_DAYS]);
        $removed = 0;

        try {
            $previous = null;
            do {
                $ids = $nextBatch($batch);
                if ($ids === []) {
                    break;
                }
                // Guard: a batch that comes back unchanged, or a delete that
                // removes nothing, would otherwise spin the job forever.
                if ($ids === $previous) {
                    $log->warning('login_approval.cleanup.stalled', ['reason' => 'same_batch', 'removed' => $removed]);
                    break;
                }

                $deleted = $delete($ids);
                $removed += $deleted;
                if ($deleted === 0) {
                    $log->warning('login_approval.cleanup.stalled', ['reason' => 'nothing_deleted', 'removed' => $removed]);
                    break;
                }
                $previous = $ids;
            } while (count($ids) === $batch);
        } catch (\Throwable $e) {
            $log->error('login_approval.cleanup.failed', [
                'expired' => $expired,
                'removed' => $removed,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $e::class,
            ]);

            throw $e;
        }

        $log->info('login_approval.cleanup.completed', [
            'expired' => $expired,
            'removed' => $removed,
            'retention_days' => Rules::RETENTION_DAYS,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return $removed;
    }
}
