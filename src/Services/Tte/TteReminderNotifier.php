<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppNotifier;
use Nawasara\AsnPortal\Support\Tte\TteReminderSchedule;

/**
 * Daily (WIB morning) TTE expiry notices at 30, 14, 7 and 1 days before
 * the reminder's end date (FR-37b), through the Kisara notifier on the
 * always-on security topic `security.tte_expiring` (inbox row + push).
 *
 * Idempotent per (reminder, end date, threshold): the sent list is claimed
 * with a compare-and-set update before sending and released when the inbox
 * row could not be written, so a rerun the same day sends nothing twice.
 */
class TteReminderNotifier
{
    public const TOPIC = 'security.tte_expiring';

    public function __construct(
        private readonly TteReminderStore $store,
        private readonly KisaraAppNotifier $notifier,
    ) {}

    /** @return array{candidates: int, due: int, sent: int, skipped: int} */
    public function run(?\DateTimeInterface $now = null): array
    {
        $started = microtime(true);
        $now = \DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $counts = ['candidates' => 0, 'due' => 0, 'sent' => 0, 'skipped' => 0];
        Log::info('tte.reminder_notify started', ['thresholds' => TteReminderSchedule::THRESHOLDS]);

        try {
            $wib = new \DateTimeZone('Asia/Jakarta');
            $today = $now->setTimezone($wib)->format('Y-m-d');
            $last = $now->setTimezone($wib)->modify('+'.max(TteReminderSchedule::THRESHOLDS).' days')->format('Y-m-d');

            foreach ($this->store->endingBetween($today, $last) as $row) {
                $counts['candidates']++;
                $threshold = TteReminderSchedule::dueThreshold(TteReminderSchedule::daysLeft($row->cert_not_after, $now));
                if ($threshold === null) {
                    continue;
                }
                $counts['due']++;

                $claim = TteReminderSchedule::claim($row->notified_until, $row->notified_days, $row->cert_not_after, $threshold);
                if ($claim === null || ! $this->store->claimNotified($row->id, $row->notified_until, $row->notified_days, $claim['until'], $claim['days'])) {
                    $counts['skipped']++;

                    continue;
                }

                $sent = $this->notifier->send(
                    $row->sub,
                    self::TOPIC,
                    TteReminderSchedule::title($threshold),
                    TteReminderSchedule::body($row->cert_not_after),
                    ['type' => 'tte', 'id' => 'tte-expiring', 'route' => TteReminderSchedule::ROUTE],
                );

                if ($sent === null) {
                    $this->store->releaseNotified($row->id, $row->notified_until, $row->notified_days);
                    $counts['skipped']++;

                    continue;
                }
                $counts['sent']++;
            }
        } catch (\Throwable $e) {
            Log::error('tte.reminder_notify failed', $counts + ['error' => $e::class, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);

            throw $e;
        }

        Log::info('tte.reminder_notify completed', $counts + ['duration_ms' => (int) round((microtime(true) - $started) * 1000)]);

        return $counts;
    }
}
