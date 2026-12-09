<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval;
use Nawasara\AsnPortal\Support\KisaraAppLoginApprovalView;
use Nawasara\AsnPortal\Support\KisaraAppUsagePresenter;

/**
 * Aggregate usage of the Kisara mobile app (FR-21). Counts only, cached
 * CACHE_TTL seconds: three small aggregate queries, no per-ASN rows.
 *
 * Index use (see the T-07 and T-08 migrations):
 *  - devices: one pass over the whole table (<= ~15k rows); `last_seen_at`
 *    and `revoked_at` have no index and need none at this size.
 *  - notifications: range on `created_at` served by
 *    nawasara_kisara_app_notifications_created_index, then GROUP BY type.
 *  - attendance interest: COUNT(*) of <= ~12k rows (one per ASN, FR-26).
 *  - sign-in approvals (FR-27): range on `created_at` served by
 *    nawasara_kisara_app_login_approvals_created_index, GROUP BY status,
 *    reason. The table keeps exactly the 30 days counted.
 */
class UsageSummary
{
    public const CACHE_KEY = 'nawasara-asn-portal:kisara-app-usage';

    public const CACHE_TTL = 600;

    public const ACTIVE_DAYS = 30;

    public const NOTIFICATION_DAYS = 7;

    /** @return array<string, mixed> KisaraAppUsagePresenter::present() plus `generated_at` (unix) */
    public function get(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => $this->compute());
    }

    public function refresh(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function compute(): array
    {
        // The store reviewer (D-15) is not an ASN: left out of every count.
        $reviewerSubs = DB::table('nawasara_kisara_app_devices')
            ->where('nip', KisaraAppIdentity::REVIEWER_NIP)
            ->select('sub');

        $devices = DB::table('nawasara_kisara_app_devices')
            ->where('nip', '!=', KisaraAppIdentity::REVIEWER_NIP)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN revoked_at IS NULL THEN 1 ELSE 0 END) as active')
            ->first();

        $activeAsn = DB::table('nawasara_kisara_app_devices')
            ->where('last_seen_at', '>=', now()->subDays(self::ACTIVE_DAYS))
            ->where('nip', '!=', KisaraAppIdentity::REVIEWER_NIP)
            ->distinct()
            ->count('sub');

        $types = DB::table('nawasara_kisara_app_notifications')
            ->where('created_at', '>=', now()->subDays(self::NOTIFICATION_DAYS))
            ->whereNotIn('sub', $reviewerSubs)
            ->selectRaw('type, COUNT(*) as total, SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as unread')
            ->groupBy('type')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        $attendanceInterest = app(AttendanceInterest::class)->total();

        return KisaraAppUsagePresenter::present((array) $devices, $activeAsn, $types, $attendanceInterest)
            + ['login_approvals' => $this->loginApprovals(), 'generated_at' => now()->getTimestamp()];
    }

    /** 30-day sign-in approval counts; null when they could not be read (the view says so). */
    private function loginApprovals(): ?array
    {
        try {
            $now = now();
            $rows = DB::table('nawasara_kisara_app_login_approvals')
                ->where('created_at', '>=', $now->copy()->subDays(KisaraAppLoginApproval::RETENTION_DAYS))
                ->selectRaw('status, reason, COUNT(*) as total, SUM(CASE WHEN started_pause THEN 1 ELSE 0 END) as pauses, SUM(CASE WHEN status = ? AND expires_at <= ? THEN 1 ELSE 0 END) as stale', [KisaraAppLoginApproval::PENDING, $now])
                ->groupBy('status', 'reason')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('kisara_app.usage login approvals failed', ['error' => $e::class]);

            return null;
        }

        return KisaraAppLoginApprovalView::stats($rows);
    }
}
