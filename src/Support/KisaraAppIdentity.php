<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Pure rules behind GET /kisara-app/me: is this token an active ASN, and
 * what may the mobile app be told about them.
 *
 * Allow-list on purpose (AGENTS.md §10a): only name, nip and opd leave the
 * API, whatever else the token or registry carries.
 */
final class KisaraAppIdentity
{
    public const NOT_ASN = 'not_asn';

    public const ACCOUNT_DISABLED = 'account_disabled';

    /**
     * The employee realm signs in with the NIP (18 digits) as username, so a
     * username of any other shape is not an ASN (admin, service account).
     * `$accountEnabled` is the Keycloak snapshot flag; null means the account
     * is not in the snapshot yet (synced hourly), which is not "disabled",
     * same rule as KisaraAccess.
     *
     * @param  array<string, mixed>  $claims
     * @return array{eligible: bool, reason: ?string}
     */
    public static function eligibility(array $claims, ?bool $accountEnabled): array
    {
        if (self::nip($claims) === null) {
            return ['eligible' => false, 'reason' => self::NOT_ASN];
        }

        if ($accountEnabled === false) {
            return ['eligible' => false, 'reason' => self::ACCOUNT_DISABLED];
        }

        return ['eligible' => true, 'reason' => null];
    }

    /**
     * Whether /me must revoke every push device of the account: anyone not
     * eligible (disabled account, not an ASN) must stop receiving notices.
     * An account missing from the snapshot is eligible, so it keeps them.
     *
     * @param  array{eligible: bool, reason: ?string}  $decision
     */
    public static function revokesDevices(array $decision): bool
    {
        return ! $decision['eligible'];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array{name: ?string, nip: ?string, opd: ?string, avatar_initials: string}
     */
    public static function present(array $claims, ?string $opd): array
    {
        $name = $claims['name'] ?? null;

        return [
            'name' => is_string($name) && $name !== '' ? $name : null,
            'nip' => self::nip($claims),
            'opd' => $opd !== null && $opd !== '' ? $opd : null,
            'avatar_initials' => self::initials(is_string($name) ? $name : ''),
        ];
    }

    /** Up to two capital letters: first letters of the first and last words; "" when no name. */
    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return '';
        }
        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[count($words) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    /** @param  array<string, mixed>  $claims */
    public static function nip(array $claims): ?string
    {
        $username = $claims['preferred_username'] ?? null;

        return is_string($username) && preg_match('/^\d{18}$/', $username) === 1 ? $username : null;
    }
}
