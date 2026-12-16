<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Identities used to ask BSrE about a TTE account: an email or a NIK.
 * Validation, masking for display and audit, and the identities tried for
 * the ASN's own account.
 *
 * Own account (D-26): only official addresses (exactly @ponorogo.go.id)
 * ever go to BSrE; a private address or a NIK is never sent for the app.
 * The admin page may still look up anyone by NIK or email (audited).
 */
final class TteIdentity
{
    public const EMAIL = 'email';

    public const NIK = 'nik';

    public const OFFICIAL_DOMAIN = 'ponorogo.go.id';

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

    /** Official address of the Pemkab: exactly this domain, any case, no subdomain. */
    public static function isOfficialEmail(mixed $value): bool
    {
        $email = self::normalizeEmail($value);

        return $email !== null && str_ends_with($email, '@'.self::OFFICIAL_DOMAIN);
    }

    /**
     * "pr***go@ponorogo.go.id": first two and last two characters of a local
     * part of seven characters or more; a shorter one keeps only its first
     * character ("a***@ponorogo.go.id"), so little of a short name shows.
     */
    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '***';
        }
        $local = substr($email, 0, $at);
        $masked = mb_strlen($local) <= 6
            ? mb_substr($local, 0, 1).'***'
            : mb_substr($local, 0, 2).'***'.mb_substr($local, -2);

        return $masked.substr($email, $at);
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
     * The token's `email` claim, only when Keycloak marks it verified
     * (`email_verified` === true): an unverified address may belong to
     * someone else (review S2).
     *
     * @param  array<string, mixed>  $claims
     */
    public static function verifiedClaimEmail(array $claims): ?string
    {
        $email = $claims['email'] ?? null;

        return ($claims['email_verified'] ?? null) === true && is_string($email) ? $email : null;
    }

    /**
     * Own-account order (FR-37, D-26): the Kisara Mail mailbox, then the
     * account email, each only when it is an official address. Invalid,
     * private and repeated values are dropped.
     *
     * @return list<array{kind: string, value: string}>
     */
    public static function ownCandidates(?string $mailbox, ?string $accountEmail): array
    {
        $candidates = [];
        foreach ([$mailbox, $accountEmail] as $email) {
            if (! self::isOfficialEmail($email)) {
                continue;
            }
            $email = self::normalizeEmail($email);
            if (! in_array($email, array_column($candidates, 'value'), true)) {
                $candidates[] = ['kind' => self::EMAIL, 'value' => $email];
            }
        }

        return $candidates;
    }
}
