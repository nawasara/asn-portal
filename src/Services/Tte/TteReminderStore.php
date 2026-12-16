<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Stored TTE expiry reminders (FR-37b, D-27), table
 * nawasara_kisara_app_tte_reminders. The NIK is encrypted with the app key
 * (Crypt) and decrypted only by the weekly refresh; the app and /home see
 * the last four digits. Owner methods are keyed by the caller's own `sub`.
 */
class TteReminderStore
{
    public const TABLE = 'nawasara_kisara_app_tte_reminders';

    /** @return array{cert_not_after: ?string, checked_at: ?string, nik_last4: string}|null */
    public function forSub(string $sub): ?array
    {
        $row = DB::table(self::TABLE)->where('sub', $sub)->first(['cert_not_after', 'checked_at', 'nik_last4']);
        if ($row === null) {
            return null;
        }

        return [
            'cert_not_after' => $row->cert_not_after === null ? null : substr((string) $row->cert_not_after, 0, 10),
            'checked_at' => $row->checked_at === null ? null : (string) $row->checked_at,
            'nik_last4' => (string) $row->nik_last4,
        ];
    }

    /** Turn on or replace the caller's reminder. Resets the sent-reminder list. */
    public function save(string $sub, string $nik, ?string $certNotAfter): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s');

        DB::table(self::TABLE)->upsert(
            [[
                'sub' => $sub,
                'nik_encrypted' => Crypt::encryptString($nik),
                'nik_last4' => substr($nik, -4),
                'cert_not_after' => $certNotAfter,
                'checked_at' => $now,
                'notified_until' => null,
                'notified_days' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['sub'],
            ['nik_encrypted', 'nik_last4', 'cert_not_after', 'checked_at', 'notified_until', 'notified_days', 'updated_at'],
        );
    }

    /** Turn off: removes the NIK and the date at once. Returns whether a row existed. */
    public function delete(string $sub): bool
    {
        return DB::table(self::TABLE)->where('sub', $sub)->delete() > 0;
    }

    /**
     * Every reminder, in id order and chunks, with the NIK decrypted (null
     * when it cannot be decrypted, e.g. after an APP_KEY rotation).
     *
     * @param  callable(object{id: int, sub: string, nik: ?string, cert_not_after: ?string}): void  $each
     */
    public function eachForRefresh(callable $each, int $chunk = 100): void
    {
        DB::table(self::TABLE)->select(['id', 'sub', 'nik_encrypted', 'cert_not_after'])->orderBy('id')
            ->chunkById($chunk, function ($rows) use ($each) {
                foreach ($rows as $row) {
                    try {
                        $nik = Crypt::decryptString((string) $row->nik_encrypted);
                    } catch (\Throwable) {
                        $nik = null;
                    }
                    $each((object) ['id' => (int) $row->id, 'sub' => (string) $row->sub, 'nik' => $nik, 'cert_not_after' => $row->cert_not_after === null ? null : substr((string) $row->cert_not_after, 0, 10)]);
                }
            });
    }

    public function updateDate(int $id, ?string $certNotAfter): void
    {
        DB::table(self::TABLE)->where('id', $id)->update([
            'cert_not_after' => $certNotAfter,
            'checked_at' => now('UTC')->format('Y-m-d H:i:s'),
            'updated_at' => now('UTC')->format('Y-m-d H:i:s'),
        ]);
    }

    public function deleteById(int $id): void
    {
        DB::table(self::TABLE)->where('id', $id)->delete();
    }

    /**
     * Reminders whose end date is within [from, to] (Y-m-d).
     *
     * @return list<object{id: int, sub: string, cert_not_after: string, notified_until: ?string, notified_days: ?string}>
     */
    public function endingBetween(string $from, string $to): array
    {
        return DB::table(self::TABLE)
            ->whereBetween('cert_not_after', [$from, $to])
            ->orderBy('id')
            ->get(['id', 'sub', 'cert_not_after', 'notified_until', 'notified_days'])
            ->map(fn ($r) => (object) [
                'id' => (int) $r->id,
                'sub' => (string) $r->sub,
                'cert_not_after' => substr((string) $r->cert_not_after, 0, 10),
                'notified_until' => $r->notified_until === null ? null : substr((string) $r->notified_until, 0, 10),
                'notified_days' => $r->notified_days === null ? null : (string) $r->notified_days,
            ])
            ->all();
    }

    /**
     * Compare-and-set of the sent list: succeeds only when nobody changed it
     * since it was read, so two runs cannot both send the same reminder.
     */
    public function claimNotified(int $id, ?string $oldUntil, ?string $oldDays, string $newUntil, string $newDays): bool
    {
        $query = DB::table(self::TABLE)->where('id', $id);
        $oldUntil === null ? $query->whereNull('notified_until') : $query->where('notified_until', $oldUntil);
        $oldDays === null ? $query->whereNull('notified_days') : $query->where('notified_days', $oldDays);

        return $query->update(['notified_until' => $newUntil, 'notified_days' => $newDays]) === 1;
    }

    /** Undo a claim whose notice could not be written. */
    public function releaseNotified(int $id, ?string $until, ?string $days): void
    {
        DB::table(self::TABLE)->where('id', $id)->update(['notified_until' => $until, 'notified_days' => $days]);
    }
}
