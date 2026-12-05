<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Psr\Log\LoggerInterface;

/**
 * The batch loop of one announcement send: resolve a chunk of recipients,
 * store their inbox rows (and the resume cursor), push to the ones just
 * stored, repeat. No framework: the three steps are passed in, so the loop
 * and its log lines are testable without a database.
 *
 * Logs `kisara_app.announcement.send.started`, then `.completed` (count,
 * batches, withdrawn, duration_ms) or `.failed` (count so far, error class,
 * duration_ms) once, and rethrows so the queue can retry. A retry starts
 * after the last stored cursor, so a batch is never stored twice.
 */
final class AnnouncementFanOut
{
    /**
     * @param  callable(int): (array{cursor: int, subs: list<string>}|null)  $nextChunk  recipients after a cursor; null when done
     * @param  callable(list<string>, int): (list<string>|null)  $store  write the rows and the cursor; returns the subs newly stored, null when the announcement was withdrawn
     * @param  callable(list<string>): void  $push  push to these subs (must not throw)
     * @param  array<string, scalar|null>  $context  extra log fields (target, ...)
     * @param  int  $previousCount  recipients stored by earlier runs, so `count` is the total after a retry
     * @return array{count: int, batches: int, withdrawn: bool}
     */
    public static function run(
        LoggerInterface $log,
        int $announcementId,
        int $cursor,
        callable $nextChunk,
        callable $store,
        callable $push,
        array $context = [],
        int $previousCount = 0,
    ): array {
        $started = hrtime(true);
        $result = ['count' => $previousCount, 'batches' => 0, 'withdrawn' => false];
        $fields = ['announcement_id' => $announcementId] + $context;

        $log->info('kisara_app.announcement.send.started', $fields + ['cursor' => $cursor]);

        try {
            while (($chunk = $nextChunk($cursor)) !== null) {
                $cursor = $chunk['cursor'];
                $stored = $store($chunk['subs'], $cursor);

                if ($stored === null) {
                    $result['withdrawn'] = true;
                    break;
                }

                $result['count'] += count($stored);
                $result['batches']++;

                if ($stored !== []) {
                    $push($stored);
                }
            }
        } catch (\Throwable $e) {
            $log->error('kisara_app.announcement.send.failed', $fields + [
                'count' => $result['count'],
                'error' => $e::class,
                'duration_ms' => self::elapsed($started),
            ]);

            throw $e;
        }

        $log->info('kisara_app.announcement.send.completed', $fields + $result + ['duration_ms' => self::elapsed($started)]);

        return $result;
    }

    private static function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
