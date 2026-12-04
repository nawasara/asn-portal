<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Which devices a session revoke reaches. Pure: rows in, rows out.
 *
 * A row is `['id' => int, 'fcm_token' => string, 'keycloak_session_id' => ?string, 'revoked_at' => mixed]`.
 * Already revoked rows are never selected again.
 */
final class KisaraAppRevokeSelection
{
    /**
     * Devices signed in with one of the given Keycloak session ids.
     *
     * @param  list<array<string, mixed>>  $devices
     * @param  list<string>  $sessionIds
     * @return list<array<string, mixed>>
     */
    public static function bySessions(array $devices, array $sessionIds): array
    {
        $sessionIds = array_values(array_filter($sessionIds, fn ($id) => is_string($id) && $id !== ''));

        return array_values(array_filter(
            $devices,
            fn (array $d) => empty($d['revoked_at'])
                && is_string($d['keycloak_session_id'] ?? null)
                && in_array($d['keycloak_session_id'], $sessionIds, true),
        ));
    }

    /**
     * Every device except the one signed in with the caller's own session.
     * A device with no stored session id cannot be the caller's, so it is
     * included.
     *
     * @param  list<array<string, mixed>>  $devices
     * @return list<array<string, mixed>>
     */
    public static function exceptSession(array $devices, ?string $currentSessionId): array
    {
        return array_values(array_filter(
            $devices,
            fn (array $d) => empty($d['revoked_at'])
                && ($currentSessionId === null || $currentSessionId === '' || ($d['keycloak_session_id'] ?? null) !== $currentSessionId),
        ));
    }
}
