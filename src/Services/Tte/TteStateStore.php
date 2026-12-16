<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\DB;

/**
 * What the server remembers about an ASN's own TTE account, one row per
 * `sub` (table nawasara_kisara_app_tte_states):
 *
 *   cert_not_after / cert_recorded_at  end date of the ASN's certificate,
 *       recorded when they verify a document they signed (FR-36)
 *   status / status_matched_by / status_checked_at  last own status check
 *       (FR-37), for the home warning
 *
 * Every method is keyed by the caller's own `sub`; nothing here takes
 * another person's identity. No NIK or email is stored.
 */
class TteStateStore
{
    public const TABLE = 'nawasara_kisara_app_tte_states';

    /** @return array{status: ?string, status_matched_by: ?string, status_checked_at: ?string, cert_not_after: ?string, cert_recorded_at: ?string}|null */
    public function forSub(string $sub): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('sub', $sub)
            ->first(['status', 'status_matched_by', 'status_checked_at', 'cert_not_after', 'cert_recorded_at']);

        return $row === null ? null : (array) $row;
    }

    /**
     * Keep the later of the stored and the new end date: verifying an older
     * document signed with a previous certificate must not move it back.
     */
    public function recordCertificate(string $sub, \DateTimeImmutable $notAfter): void
    {
        $value = $notAfter->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $now = now();

        DB::transaction(function () use ($sub, $value, $now) {
            $current = DB::table(self::TABLE)->where('sub', $sub)->lockForUpdate()->value('cert_not_after');
            if ($current !== null && (string) $current >= $value) {
                return;
            }

            DB::table(self::TABLE)->upsert(
                [['sub' => $sub, 'cert_not_after' => $value, 'cert_recorded_at' => $now, 'created_at' => $now, 'updated_at' => $now]],
                ['sub'],
                ['cert_not_after', 'cert_recorded_at', 'updated_at'],
            );
        });
    }

    public function recordStatus(string $sub, string $status, ?string $matchedBy): void
    {
        $now = now();

        DB::table(self::TABLE)->upsert(
            [['sub' => $sub, 'status' => $status, 'status_matched_by' => $matchedBy, 'status_checked_at' => $now, 'created_at' => $now, 'updated_at' => $now]],
            ['sub'],
            ['status', 'status_matched_by', 'status_checked_at', 'updated_at'],
        );
    }
}
