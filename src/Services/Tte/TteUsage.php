<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Counts of Cek TTE use (FR-38 statistics), table
 * nawasara_kisara_app_tte_checks: one row per verification or status check,
 * with its outcome and duration only. No sub, NIK, email or document: the
 * admin page shows totals, never who checked what.
 *
 * Rows older than RETENTION_DAYS are deleted daily (prune()).
 */
class TteUsage
{
    public const TABLE = 'nawasara_kisara_app_tte_checks';

    public const KIND_VERIFY = 'verify';

    public const KIND_STATUS = 'status';

    public const SOURCE_APP = 'app';

    public const SOURCE_ADMIN = 'admin';

    public const RETENTION_DAYS = 90;

    public const SUMMARY_DAYS = 14;

    public const CACHE_KEY = 'nawasara-asn-portal:tte-usage';

    public const CACHE_TTL = 300;

    private const PRUNE_BATCH = 5000;

    /** Never throws: a missing statistics row must not fail the check itself. */
    public function record(string $kind, string $source, string $outcome, int $durationMs): void
    {
        try {
            DB::table(self::TABLE)->insert([
                'kind' => $kind,
                'source' => $source,
                'outcome' => mb_substr($outcome, 0, 40),
                'duration_ms' => max(0, $durationMs),
                'created_at' => now('UTC')->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warning('tte.usage record failed', ['kind' => $kind, 'error' => $e::class]);
        }
    }

    /**
     * App use of the last SUMMARY_DAYS days: per day (WIB) and per outcome.
     * Range on created_at (index), grouped in PHP: a few hundred rows a day.
     *
     * @return array{days: list<array{date: string, verify: int, status: int}>, verify_outcomes: array<string, int>, status_outcomes: array<string, int>, generated_at: int}
     */
    public function summary(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
            $wib = new \DateTimeZone('Asia/Jakarta');
            $start = now('UTC')->setTimezone($wib)->startOfDay()->subDays(self::SUMMARY_DAYS - 1);

            $days = [];
            for ($i = 0; $i < self::SUMMARY_DAYS; $i++) {
                $days[$start->copy()->addDays($i)->format('Y-m-d')] = ['verify' => 0, 'status' => 0];
            }
            $outcomes = [self::KIND_VERIFY => [], self::KIND_STATUS => []];

            DB::table(self::TABLE)
                ->where('source', self::SOURCE_APP)
                ->where('created_at', '>=', $start->copy()->utc()->format('Y-m-d H:i:s'))
                ->orderBy('id')
                ->select(['kind', 'outcome', 'created_at'])
                ->chunk(2000, function ($rows) use (&$days, &$outcomes, $wib) {
                    foreach ($rows as $row) {
                        $day = (new \DateTimeImmutable((string) $row->created_at, new \DateTimeZone('UTC')))->setTimezone($wib)->format('Y-m-d');
                        if (isset($days[$day][$row->kind])) {
                            $days[$day][$row->kind]++;
                        }
                        if (isset($outcomes[$row->kind])) {
                            $outcomes[$row->kind][$row->outcome] = ($outcomes[$row->kind][$row->outcome] ?? 0) + 1;
                        }
                    }
                });

            arsort($outcomes[self::KIND_VERIFY]);
            arsort($outcomes[self::KIND_STATUS]);

            $list = [];
            foreach (array_reverse($days, true) as $date => $counts) {
                $list[] = ['date' => $date] + $counts;
            }

            return [
                'days' => $list,
                'verify_outcomes' => $outcomes[self::KIND_VERIFY],
                'status_outcomes' => $outcomes[self::KIND_STATUS],
                'generated_at' => time(),
            ];
        });
    }

    public function refresh(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Deletes rows past the retention in batches. Returns how many. */
    public function prune(): int
    {
        $started = microtime(true);
        $cutoff = now('UTC')->subDays(self::RETENTION_DAYS)->format('Y-m-d H:i:s');
        $removed = 0;

        try {
            do {
                $ids = DB::table(self::TABLE)->where('created_at', '<', $cutoff)->orderBy('id')->limit(self::PRUNE_BATCH)->pluck('id');
                $removed += $ids->isEmpty() ? 0 : DB::table(self::TABLE)->whereIn('id', $ids)->delete();
            } while ($ids->count() === self::PRUNE_BATCH);
        } catch (\Throwable $e) {
            Log::error('tte.usage prune failed', ['removed' => $removed, 'error' => $e::class]);

            return $removed;
        }

        Log::info('tte.usage prune completed', ['removed' => $removed, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);

        return $removed;
    }
}
