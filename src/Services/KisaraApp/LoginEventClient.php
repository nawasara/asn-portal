<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Nawasara\Keycloak\Services\KeycloakClient;

/**
 * KeycloakClient plus one read that THROWS on failure. The shared
 * getEvents() answers [] for an error, which the detector would read as
 * "no sign-ins" and move its read point past events it never saw.
 * Reuses the client's token, realm and Vault handling (getOrFail).
 */
class LoginEventClient extends KeycloakClient
{
    /**
     * One page of realm LOGIN events at or after `$fromMs`, oldest first.
     * `dateFrom` in epoch ms and `direction` need Keycloak 24 or later.
     *
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException  code = HTTP status (0 when unreachable)
     */
    public function loginEventsOrFail(int $fromMs, int $first, int $max): array
    {
        return $this->getOrFail('/events', [
            'type' => 'LOGIN',
            'dateFrom' => (string) $fromMs,
            'direction' => 'asc',
            'first' => $first,
            'max' => $max,
        ]);
    }
}
