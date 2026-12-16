<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Reads a BSrE profile (Esign Client GET /api/user/profile/{nik}, FR-37b).
 *
 * Allow-list: only the NIP (to match the caller), the account status and
 * the latest certificate end date leave this class. Name, email, subject
 * DN, PEM certificates and serials are dropped here and never stored,
 * returned or logged.
 *
 * `berlaku_sampai` is a WIB calendar date written dd-mm-yyyy; the latest
 * one across `sertifikat[]` is kept as Y-m-d.
 */
final class TteProfile
{
    /**
     * @param  array<string, mixed>  $json  decoded answer
     * @return array{nip: string, status_user: ?string, valid_until: ?string}|null  null when it is not a usable profile
     */
    public static function parse(array $json): ?array
    {
        $data = $json['data'] ?? null;
        if (($json['success'] ?? null) !== true || ! is_array($data)) {
            return null;
        }
        $nip = TteValues::text($data['nip'] ?? null, 32);
        if ($nip === null) {
            return null;
        }

        $latest = null;
        foreach (is_array($data['sertifikat'] ?? null) ? $data['sertifikat'] : [] as $certificate) {
            $date = is_array($certificate) ? self::date($certificate['berlaku_sampai'] ?? null) : null;
            if ($date !== null && ($latest === null || $date > $latest)) {
                $latest = $date;
            }
        }

        $status = TteValues::text($data['status_user'] ?? null, 40);

        return ['nip' => $nip, 'status_user' => $status === null ? null : TteValues::code($status), 'valid_until' => $latest];
    }

    /** "13-12-2028" → "2028-12-13"; anything else (or an impossible date) → null. */
    public static function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', trim($value), $m) !== 1) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? "{$m[3]}-{$m[2]}-{$m[1]}" : null;
    }

    /** The profile is the caller's own: exact NIP match (D-27). */
    public static function belongsTo(?array $profile, string $nip): bool
    {
        $nip = trim($nip);

        return $profile !== null && $nip !== '' && trim((string) $profile['nip']) === $nip;
    }
}
