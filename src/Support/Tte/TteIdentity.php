<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Identities used to ask BSrE about a TTE account (D-21): an email or a
 * NIK. Validation, masking for display and audit, and the order tried for
 * the ASN's own account.
 *
 * A NIK is never stored or logged by the server; the app keeps it on the
 * phone and sends it only with a status check (FR-37).
 */
final class TteIdentity
{
    public const EMAIL = 'email';

    public const NIK = 'nik';

    public static function validNik(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{16}$/', $value) === 1 && $value !== str_repeat('0', 16);
    }

    public static function normalizeEmail(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = mb_strtolower(trim($value));

        return $value !== '' && strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : null;
    }

    /** "pe***@ponorogo.go.id": two characters of the local part at most. */
    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '***';
        }

        return mb_substr(substr($email, 0, $at), 0, 2).'***'.substr($email, $at);
    }

    /** "************0001": the last four digits only. */
    public static function maskNik(string $nik): string
    {
        return str_repeat('*', max(0, strlen($nik) - 4)).substr($nik, -4);
    }

    public static function mask(string $kind, string $value): string
    {
        return $kind === self::NIK ? self::maskNik($value) : self::maskEmail($value);
    }

    /**
     * Own-account order (FR-37): the Kisara Mail mailbox, then the account
     * email, then the NIK the ASN typed. Invalid and repeated values dropped.
     *
     * @return list<array{kind: string, value: string}>
     */
    public static function ownCandidates(?string $mailbox, ?string $accountEmail, ?string $nik): array
    {
        $candidates = [];
        foreach ([$mailbox, $accountEmail] as $email) {
            $email = self::normalizeEmail($email);
            if ($email !== null && ! in_array($email, array_column($candidates, 'value'), true)) {
                $candidates[] = ['kind' => self::EMAIL, 'value' => $email];
            }
        }
        if (self::validNik($nik)) {
            $candidates[] = ['kind' => self::NIK, 'value' => $nik];
        }

        return $candidates;
    }
}
