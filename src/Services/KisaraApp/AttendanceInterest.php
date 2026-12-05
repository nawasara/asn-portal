<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\AttendanceInterest as Interest;
use Nawasara\AsnPortal\Support\KisaraAppTeasers;
use Psr\Log\LoggerInterface;

/**
 * Interest of ASN in the coming attendance module (FR-26, D-13): record,
 * cancel, look up, count. Record and cancel are idempotent per `sub` (the
 * unique index decides), and their log lines carry a keyed hash of the
 * sub, never the sub itself.
 */
class AttendanceInterest
{
    /** @return bool true when a new row was written, false when it was already there */
    public function record(string $sub): bool
    {
        return self::recordWith(Log::channel(), $sub, self::secret(), fn (string $sub) => Interest::query()->insertOrIgnore([
            'sub' => $sub,
            'created_at' => now(),
        ]) > 0);
    }

    /** @return bool true when a row was removed */
    public function cancel(string $sub): bool
    {
        return self::cancelWith(Log::channel(), $sub, self::secret(), fn (string $sub) => Interest::where('sub', $sub)->delete());
    }

    public function isInterested(string $sub): bool
    {
        return Interest::where('sub', $sub)->exists();
    }

    public function total(): int
    {
        return Interest::query()->count();
    }

    /**
     * The write and its log line, without the database.
     *
     * @param  callable(string): bool  $insert  true when a row was inserted
     */
    public static function recordWith(LoggerInterface $log, string $sub, string $secret, callable $insert): bool
    {
        $created = $insert($sub);
        $log->info('attendance_interest.recorded', [
            'sub_hash' => KisaraAppTeasers::subHash($sub, $secret),
            'outcome' => $created ? 'created' : 'unchanged',
        ]);

        return $created;
    }

    /**
     * @param  callable(string): int  $delete  rows deleted
     */
    public static function cancelWith(LoggerInterface $log, string $sub, string $secret, callable $delete): bool
    {
        $removed = $delete($sub) > 0;
        $log->info('attendance_interest.cancelled', [
            'sub_hash' => KisaraAppTeasers::subHash($sub, $secret),
            'outcome' => $removed ? 'removed' : 'unchanged',
        ]);

        return $removed;
    }

    private static function secret(): string
    {
        return (string) config('app.key');
    }
}
