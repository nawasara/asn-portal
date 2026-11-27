<?php

namespace Nawasara\AsnPortal\Services;

use Nawasara\AsnPortal\Models\PortalApp;
use Nawasara\AsnPortal\Support\SessionPresenter;
use Nawasara\Keycloak\Services\KeycloakClient;

/**
 * The employee realm, as the account portal needs it.
 *
 * Every method takes the Keycloak user id (= token `sub`) of the CALLER;
 * controllers never pass an id from the request. Ownership of sub-resources
 * (a credential, a session) is checked against this user's own list before
 * anything is changed.
 */
class KeycloakDirectory
{
    public const ATTR_WHATSAPP = 'whatsapp_number';

    public const ATTR_WHATSAPP_VERIFIED_AT = 'whatsapp_verified_at';

    protected ?KeycloakClient $client = null;

    public function client(): KeycloakClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $client = app(KeycloakClient::class);
        $realm = config('nawasara-asn-portal.keycloak.realm');

        // Null = the default client (Vault group `keycloak`), which is the
        // employee realm in every Nawasara install.
        if (is_string($realm) && $realm !== '') {
            $client = $client->forRealm($realm, config('nawasara-asn-portal.keycloak.vault_group') ?: null);
        }

        return $this->client = $client;
    }

    public function user(string $sub): ?array
    {
        return $this->client()->getUser($sub);
    }

    public function findByNip(string $nip): ?array
    {
        return $this->client()->findUserByUsername($nip);
    }

    /** @return list<array<string, mixed>> */
    public function credentials(string $sub): array
    {
        return $this->client()->getUserCredentials($sub);
    }

    public function deleteCredential(string $sub, string $credentialId): bool
    {
        return $this->client()->deleteUserCredential($sub, $credentialId);
    }

    public function renameCredential(string $sub, string $credentialId, string $label): bool
    {
        return $this->client()->setCredentialLabel($sub, $credentialId, $label);
    }

    /**
     * Remove every authenticator app (credential type `otp`) of a user, so
     * Keycloak asks them to set one up at the next sign-in. Same effect as
     * the old portal's KeycloakService::resetOtp().
     */
    public function resetAuthenticators(string $sub): bool
    {
        foreach ($this->credentials($sub) as $credential) {
            if (($credential['type'] ?? null) === 'otp' && is_string($credential['id'] ?? null)) {
                if (! $this->deleteCredential($sub, $credential['id'])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Semua sesi milik pengguna: online DAN offline (sesi 30 hari).
     *
     * Sesi offline yang sesi online-nya sudah berakhir (lewat SSO idle 30
     * menit) tidak terlihat di daftar biasa, padahal tokennya masih berlaku
     * sampai 30 hari. Tanpa ini, "Keluar dari semua perangkat lain" melewatkan
     * laptop yang hilang. Lihat docs/plan/sesi-30-hari.md (S-06).
     *
     * ⚠️ MELEMPAR bila Keycloak tidak menjawab, alih-alih memulangkan daftar
     * yang kurang. Daftar yang diam-diam tidak lengkap membuat pegawai diberi
     * tahu "perangkat lain sudah dikeluarkan" padahal belum.
     *
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException
     */
    public function sessions(string $sub): array
    {
        $online = $this->client()->getUserSessionsOrFail($sub);
        $offline = [];
        $uuids = $this->offlineClientUuids();

        foreach ($uuids as $clientId => $uuid) {
            try {
                $list = $this->client()->getUserOfflineSessions($sub, $uuid);
            } catch (\RuntimeException $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }

                // Uuid lama: kliennya dibuat ulang. Cari ulang sekali; bila
                // kliennya memang sudah tidak ada, tidak ada sesi yang hilang.
                $this->forgetOfflineClientUuids();
                $fresh = $this->client()->findClientUuid($clientId);
                if ($fresh === null) {
                    \Illuminate\Support\Facades\Log::warning('asn-portal: offline session client no longer exists', ['client_id' => $clientId]);

                    continue;
                }
                $list = $this->client()->getUserOfflineSessions($sub, $fresh);
            }

            foreach ($list as $session) {
                $offline[] = $session;
            }
        }

        return SessionPresenter::withOffline($online, $offline);
    }

    /**
     * clientId => uuid klien-klien bersesi 30 hari.
     *
     * Di-cache sehari HANYA bila semua clientId ditemukan; hasil sebagian
     * (klien belum dibuat) di-cache 10 menit. Kegagalan Keycloak melempar dan
     * tidak di-cache sama sekali, supaya satu gangguan sesaat tidak membuat
     * sebuah aplikasi terlewat seharian.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException
     */
    protected function offlineClientUuids(): array
    {
        $key = $this->offlineClientCacheKey();
        $cached = \Illuminate\Support\Facades\Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $clientIds = array_values(array_filter((array) config('nawasara-asn-portal.keycloak.offline_session_clients', []), 'is_string'));
        $resolved = [];

        foreach ($clientIds as $clientId) {
            $uuid = $this->client()->findClientUuid($clientId);
            if ($uuid === null) {
                \Illuminate\Support\Facades\Log::warning('asn-portal: offline session client not found in realm', ['client_id' => $clientId]);

                continue;
            }
            $resolved[$clientId] = $uuid;
        }

        $ttl = count($resolved) === count($clientIds) ? now()->addDay() : now()->addMinutes(10);
        \Illuminate\Support\Facades\Cache::put($key, $resolved, $ttl);

        return $resolved;
    }

    protected function forgetOfflineClientUuids(): void
    {
        \Illuminate\Support\Facades\Cache::forget($this->offlineClientCacheKey());
    }

    protected function offlineClientCacheKey(): string
    {
        $clientIds = (array) config('nawasara-asn-portal.keycloak.offline_session_clients', []);

        return 'asn-portal:offline-client-uuids:'.md5(implode(',', $clientIds));
    }

    /**
     * The caller's devices, from the ACCOUNT API with the caller's own token.
     *
     * The admin API's session list has no user agent; Keycloak keeps it only
     * for the account API, which groups sessions by device (browser, OS).
     * `$issuer` is the token's verified `iss` (= {base}/realms/{realm}), so
     * no URL comes from the request. Failure is not an error: the page then
     * shows the IP address alone, as before.
     *
     * @return list<array<string, mixed>>
     */
    public function devices(string $issuer, string $accessToken): array
    {
        try {
            $response = \Illuminate\Support\Facades\Http::withToken($accessToken)
                ->acceptJson()
                ->timeout(8)
                ->get(rtrim($issuer, '/').'/account/sessions/devices');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('asn-portal: account device list unreachable', ['error' => $e->getMessage()]);

            return [];
        }

        if (! $response->successful()) {
            \Illuminate\Support\Facades\Log::warning('asn-portal: account device list refused', ['status' => $response->status()]);

            return [];
        }

        return array_values(array_filter((array) $response->json(), 'is_array'));
    }

    /**
     * Akhiri satu sesi di setiap tempat ia tercatat (online, offline, atau
     * keduanya, menurut penanda `_stores` dari SessionPresenter::withOffline).
     *
     * Berhasil HANYA bila semua bagiannya hilang: 2xx, atau 404 (sudah tidak
     * ada). Bila sesi online terhapus tetapi sesi offline gagal, tokennya masih
     * berlaku 30 hari, jadi itu GAGAL, bukan "dikeluarkan".
     *
     * @param  array<string, mixed>  $session  satu baris dari sessions()
     */
    public function endSession(array $session): bool
    {
        $id = $session['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return false;
        }

        $stores = (array) ($session['_stores'] ?? ['online' => true, 'offline' => true]);

        foreach (['online' => false, 'offline' => true] as $store => $offline) {
            if (empty($stores[$store])) {
                continue;
            }

            $status = $this->client()->deleteSessionStatus($id, $offline);
            if (! (($status >= 200 && $status < 300) || $status === 404)) {
                \Illuminate\Support\Facades\Log::warning('asn-portal: session not ended', ['store' => $store, 'status' => $status]);

                return false;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function events(string $sub, int $days, int $max = 200): array
    {
        return $this->client()->getUserEvents($sub, [
            'dateFrom' => now()->subDays($days)->toDateString(),
            'max' => $max,
        ]);
    }

    /**
     * Merge attributes into the user and PUT the FULL representation back.
     *
     * Not KeycloakClient::setUserAttribute(), which PUTs only `attributes`:
     * with Keycloak 26's declarative user profile a partial representation
     * can clear or fail on the other profile fields. The old portal sent the
     * whole user for that reason, and it is the behaviour proven in
     * production.
     *
     * @param  array<string, ?string>  $attributes  null removes the attribute
     */
    public function setAttributes(string $sub, array $attributes): bool
    {
        $user = $this->user($sub);

        if ($user === null) {
            return false;
        }

        $current = $user['attributes'] ?? [];

        foreach ($attributes as $key => $value) {
            if ($value === null) {
                unset($current[$key]);
            } else {
                $current[$key] = [$value];
            }
        }

        $user['attributes'] = $current;

        return $this->client()->updateUser($sub, $user);
    }

    public static function attribute(?array $user, string $key): ?string
    {
        $value = $user['attributes'][$key][0] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Keycloak client id → readable app name, from the catalog.
     *
     * @return array<string, string>
     */
    public function appNames(): array
    {
        return PortalApp::query()
            ->whereNotNull('keycloak_client_id')
            ->pluck('name', 'keycloak_client_id')
            ->all();
    }
}
