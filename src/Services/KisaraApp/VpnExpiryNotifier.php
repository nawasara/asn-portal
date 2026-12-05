<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Daily "VPN hampir berakhir" notices at 14 and 3 days before the end (FR-15).
 *
 * "Days left" is counted in calendar days in WIB (expiry date minus today),
 * not as elapsed 24-hour blocks: a daily job that runs at 07:00 must see an
 * account ending at 05:00 on day D as exactly 14 days left on D-14, which a
 * floor of elapsed time would call 13.
 *
 * Idempotency: one marker per (vpn id, threshold, expiry date), claimed with
 * Cache::add (atomic). The expiry date is part of the key so a renewed
 * account is warned again for its new end date. A cache is enough here: the
 * job runs once a day and a threshold matches on exactly one day, so a lost
 * marker could only repeat a notice if the cache is flushed between two runs
 * on that same day. The marker lives longer than the largest threshold, so a
 * rerun of the same day never duplicates. A marker is released when the inbox
 * row could not be written, so the next run retries.
 */
class VpnExpiryNotifier
{
    public const TOPIC = 'vpn.expiring';

    /** Days before the end at which a notice goes out. */
    public const THRESHOLDS = [14, 3];

    /** Marker lifetime in days: longer than the largest threshold. */
    public const MARKER_TTL_DAYS = 20;

    private const TIMEZONE = 'Asia/Jakarta';

    public function __construct(private readonly KisaraAppNotifier $notifier) {}

    /** @return array{candidates: int, due: int, sent: int, skipped: int} */
    public function run(?\DateTimeInterface $now = null): array
    {
        $started = microtime(true);
        $now ??= new \DateTimeImmutable('now');
        Log::info('kisara_app.vpn_expiry.started', ['thresholds' => self::THRESHOLDS]);

        $counts = ['candidates' => 0, 'due' => 0, 'sent' => 0, 'skipped' => 0];

        try {
            $model = \Nawasara\Opnsense\Models\OpnsenseVpnAccount::class;

            if (! class_exists($model)) {
                Log::info('kisara_app.vpn_expiry.completed', $counts + ['duration_ms' => $this->elapsed($started), 'note' => 'opnsense_missing']);

                return $counts;
            }

            $latest = max(self::THRESHOLDS) + 1;

            $accounts = $model::query()
                ->with('user:id,keycloak_id')
                ->where('status', '!=', $model::STATUS_REVOKED)
                ->whereNotNull('expires_at')
                ->where('expires_at', '>=', $now)
                ->where('expires_at', '<', \DateTimeImmutable::createFromInterface($now)->modify("+{$latest} days"))
                ->get();

            foreach ($accounts as $account) {
                $counts['candidates']++;
                $days = self::calendarDaysLeft($account->expires_at, $now);
                $threshold = self::dueThreshold($days);
                $sub = (string) ($account->user?->keycloak_id ?? '');

                if ($threshold === null) {
                    continue;
                }
                $counts['due']++;

                if ($sub === '') {
                    $counts['skipped']++;

                    continue;
                }

                $key = self::markerKey((int) $account->id, $threshold, self::expiryDate($account->expires_at));

                if (! Cache::add($key, 1, now()->addDays(self::MARKER_TTL_DAYS))) {
                    $counts['skipped']++;

                    continue;
                }

                $row = $this->notifier->send(
                    $sub,
                    self::TOPIC,
                    'VPN hampir berakhir',
                    self::body((string) $account->name, $threshold),
                    ['type' => 'vpn', 'id' => (string) $account->id],
                );

                if ($row === null) {
                    Cache::forget($key);
                    $counts['skipped']++;

                    continue;
                }

                $counts['sent']++;
            }
        } catch (\Throwable $e) {
            Log::error('kisara_app.vpn_expiry.failed', $counts + ['duration_ms' => $this->elapsed($started), 'error' => $e::class]);

            throw $e;
        }

        Log::info('kisara_app.vpn_expiry.completed', $counts + ['duration_ms' => $this->elapsed($started)]);

        return $counts;
    }

    /** Calendar days from today to the expiry date, both read in WIB. Negative once past. */
    public static function calendarDaysLeft(\DateTimeInterface $expiresAt, \DateTimeInterface $now): int
    {
        $tz = new \DateTimeZone(self::TIMEZONE);
        $end = \DateTimeImmutable::createFromInterface($expiresAt)->setTimezone($tz)->setTime(0, 0);
        $today = \DateTimeImmutable::createFromInterface($now)->setTimezone($tz)->setTime(0, 0);

        return (int) $today->diff($end)->format('%r%a');
    }

    /** The threshold that applies on exactly this many days left, or null. */
    public static function dueThreshold(?int $daysLeft): ?int
    {
        return $daysLeft !== null && in_array($daysLeft, self::THRESHOLDS, true) ? $daysLeft : null;
    }

    /** The expiry day in WIB, as Y-m-d (part of the marker key). */
    public static function expiryDate(\DateTimeInterface $expiresAt): string
    {
        return \DateTimeImmutable::createFromInterface($expiresAt)
            ->setTimezone(new \DateTimeZone(self::TIMEZONE))
            ->format('Y-m-d');
    }

    public static function markerKey(int $vpnId, int $threshold, string $expiryDate): string
    {
        return "kisara_app.vpn_expiring:{$vpnId}:{$threshold}:{$expiryDate}";
    }

    public static function body(string $name, int $days): string
    {
        return "VPN {$name} berakhir {$days} hari lagi";
    }

    private function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
