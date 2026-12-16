<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\Log;

/**
 * Weekly re-read of every reminder's certificate end date from BSrE
 * (FR-37b), so a renewal is picked up. One request at a time with a short
 * pause between them: the Esign Client is shared with every Pemkab app.
 *
 * - ok: date updated (may become null if no certificate is listed any more)
 * - not_found / unavailable: old date kept, retried next week
 * - NIK cannot be decrypted (APP_KEY rotated): reminder deleted, the ASN
 *   must turn it on again
 *
 * Logs one summary line; never a NIK, NIP or date per person.
 */
class TteReminderRefresher
{
    /** Pause between two BSrE calls, in microseconds. */
    public const PAUSE_US = 200_000;

    public function __construct(
        private readonly TteReminderStore $store,
        private readonly EsignClient $client,
    ) {}

    /** @return array{total: int, updated: int, kept: int, removed: int} */
    public function run(): array
    {
        $started = microtime(true);
        $counts = ['total' => 0, 'updated' => 0, 'kept' => 0, 'removed' => 0];
        Log::info('tte.reminder_refresh started');

        try {
            $this->store->eachForRefresh(function (object $row) use (&$counts) {
                $counts['total']++;
                if ($row->nik === null) {
                    $this->store->deleteById($row->id);
                    $counts['removed']++;

                    return;
                }

                $answer = $this->client->profile($row->nik);
                if ($answer['outcome'] === 'ok') {
                    $this->store->updateDate($row->id, $answer['profile']['valid_until']);
                    $counts['updated']++;
                } else {
                    $counts['kept']++;
                }

                usleep(self::PAUSE_US);
            });
        } catch (\Throwable $e) {
            Log::error('tte.reminder_refresh failed', $counts + ['error' => $e::class, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);

            throw $e;
        }

        Log::info('tte.reminder_refresh completed', $counts + ['duration_ms' => (int) round((microtime(true) - $started) * 1000)]);

        return $counts;
    }
}
