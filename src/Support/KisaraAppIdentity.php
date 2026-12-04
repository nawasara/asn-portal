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
     * @param  array<string, mixed>  $claims
     * @return array{name: ?string, nip: ?string, opd: ?string}
     */
    public static function present(array $claims, ?string $opd): array
    {
        $name = $claims['name'] ?? null;

        return [
            'name' => is_string($name) && $name !== '' ? $name : null,
            'nip' => self::nip($claims),
            'opd' => $opd !== null && $opd !== '' ? $opd : null,
        ];
    }

    /** @param  array<string, mixed>  $claims */
    public static function nip(array $claims): ?string
    {
        $username = $claims['preferred_username'] ?? null;

        return is_string($username) && preg_match('/^\d{18}$/', $username) === 1 ? $username : null;
    }
}
