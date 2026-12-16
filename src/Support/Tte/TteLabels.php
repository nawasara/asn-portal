<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Indonesian labels for the admin Cek TTE page (FR-38). The app keeps its
 * own wording with advice per status (FR-37); these are short labels.
 */
final class TteLabels
{
    /** Statuses of /api/v2/user/check/status listed in the BSrE API guide. */
    public const STATUSES = [
        'ISSUE' => 'Aktif, siap tanda tangan',
        'EXPIRED' => 'Sertifikat kedaluwarsa',
        'RENEW' => 'Sedang diperbarui',
        'WAITING_FOR_VERIFICATION' => 'Menunggu verifikasi',
        'NEW' => 'Baru didaftarkan',
        'NO_CERTIFICATE' => 'Belum punya sertifikat',
        'NOT_REGISTERED' => 'Tidak terdaftar',
        'SUSPEND' => 'Ditangguhkan',
        'REVOKE' => 'Dicabut',
        // Ours, not BSrE's: the ASN has no @ponorogo.go.id address (D-26).
        'NO_OFFICIAL_EMAIL' => 'Tanpa email dinas',
    ];

    public const CONCLUSIONS = [
        'VALID' => 'Sah',
        'NO_SIGNATURE' => 'Tidak ada tanda tangan',
    ];

    public const ERRORS = [
        'unavailable' => 'BSrE tidak terjangkau',
        'password_required' => 'Perlu sandi',
        'password_invalid' => 'Sandi salah',
    ];

    public static function status(string $status): string
    {
        return self::STATUSES[$status] ?? self::ERRORS[$status] ?? 'Status lain ('.$status.')';
    }

    public static function conclusion(string $conclusion): string
    {
        return self::CONCLUSIONS[$conclusion] ?? self::ERRORS[$conclusion] ?? 'Tidak sah atau berubah ('.$conclusion.')';
    }

    /** Badge color of nawasara-ui for a status or conclusion. */
    public static function color(string $code): string
    {
        return match ($code) {
            'ISSUE', 'VALID' => 'success',
            'NO_SIGNATURE', 'NOT_REGISTERED', 'NO_OFFICIAL_EMAIL', 'NEW', 'WAITING_FOR_VERIFICATION', 'RENEW', 'NO_CERTIFICATE' => 'warning',
            'unavailable', 'password_required', 'password_invalid' => 'neutral',
            default => 'danger',
        };
    }
}
