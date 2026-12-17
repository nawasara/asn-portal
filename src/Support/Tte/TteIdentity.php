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

    /** BSrE is asked at most this many times per own-status request. */
    public const MAX_OWN_CANDIDATES = 3;

    /** Titles written without a dot, which would otherwise pass as name tokens. */
    private const TITLES = ['dr', 'drs', 'dra', 'drg', 'ir', 'hj', 'prof'];

    /**
     * Own-account order (FR-37, D-26): the ASN's personal Kisara Mail
     * mailboxes, those whose local part carries a word of the ASN's name
     * first and the rest alphabetically, then the account email; official
     * addresses only, invalid and repeated values dropped, at most
     * MAX_OWN_CANDIDATES (with three mailboxes the account email is not asked). An ASN may hold service mailboxes linked to him
     * alone, so the first mailbox alphabetically is not always the one BSrE
     * knows.
     *
     * @param  list<string>  $mailboxes  MailboxDirectory::personalAddresses()
     * @return list<array{kind: string, value: string}>
     */
    public static function ownCandidates(array $mailboxes, ?string $accountEmail, ?string $name = null): array
    {
        $official = [];
        foreach ($mailboxes as $email) {
            if (self::isOfficialEmail($email)) {
                $official[] = self::normalizeEmail($email);
            }
        }
        $official = array_values(array_unique($official));
        sort($official);

        $tokens = self::nameTokens($name);
        $named = array_values(array_filter($official, fn (string $email) => self::carriesName($email, $tokens)));
        $ordered = array_merge($named, array_values(array_diff($official, $named)));

        if (self::isOfficialEmail($accountEmail)) {
            $ordered[] = self::normalizeEmail($accountEmail);
        }

        $candidates = [];
        foreach (array_values(array_unique($ordered)) as $email) {
            $candidates[] = ['kind' => self::EMAIL, 'value' => $email];
        }

        return array_slice($candidates, 0, self::MAX_OWN_CANDIDATES);
    }

    /**
     * Words of a person's name usable to recognise their mailbox: lowercase
     * ASCII letters only (others are dropped), at least three of them; titles dropped (anything after the
     * first comma, words written with a dot such as "Dr." or "H.", and the
     * common undotted ones).
     *
     * @return list<string>
     */
    public static function nameTokens(?string $name): array
    {
        if ($name === null) {
            return [];
        }
        $name = mb_strtolower(explode(',', $name, 2)[0]);

        $tokens = [];
        foreach (preg_split('/\s+/', trim($name)) ?: [] as $word) {
            if (str_contains($word, '.')) {
                continue;
            }
            $word = preg_replace('/[^a-z]/', '', $word) ?? '';
            if (strlen($word) >= 3 && ! in_array($word, self::TITLES, true) && ! in_array($word, $tokens, true)) {
                $tokens[] = $word;
            }
        }

        return $tokens;
    }

    /** @param  list<string>  $tokens  nameTokens() */
    private static function carriesName(string $email, array $tokens): bool
    {
        $local = substr($email, 0, (int) strrpos($email, '@'));
        foreach ($tokens as $token) {
            if (str_contains($local, $token)) {
                return true;
            }
        }

        return false;
    }
}
