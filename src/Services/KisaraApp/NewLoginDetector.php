<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Models\KisaraApp\KnownLogin;
use Nawasara\AsnPortal\Services\IpLocator;
use Nawasara\AsnPortal\Services\KeycloakDirectory;
use Nawasara\AsnPortal\Support\KisaraAppNewLogin;

/**
 * "Akun Anda dipakai masuk" (FR-14, D-08 a). Scheduled every 30 seconds
 * without overlap; one run:
 *
 *   1. read realm LOGIN events since the stored read point (paged, capped);
 *   2. record each (sub, client, network) it has not seen within the window;
 *   3. for a new one, notify the account's phones except the one whose
 *      session made the sign-in;
 *   4. store the new read point, only after 1 to 3 succeeded.
 *
 * Rules live in KisaraAppNewLogin (pure, tested); this class is the I/O.
 * A failed run logs once and leaves the read point, so the next run reads
 * the same events again: notices come late, never lost. Re-reading is safe
 * because a recorded combination is "known" the second time.
 */
class NewLoginDetector
{
    public const READ_POINT_KEY = 'kisara_app.new_login.read_point';

    public function __construct(
        private readonly KisaraAppNotifier $notifier,
        private readonly IpLocator $locator,
        private readonly KeycloakDirectory $directory,
    ) {}

    /** @return array<string, int|bool>|null  the run's counts, null when skipped */
    public function run(): ?array
    {
        if (! config('nawasara-asn-portal.kisara_app.new_login.enabled', true)) {
            return null;
        }

        $started = microtime(true);
        Log::debug('kisara_app.new_login.run.started');
        $salt = (string) (config('nawasara-asn-portal.kisara_app.new_login.salt') ?: config('app.key'));
        if ($salt === '') {
            Log::error('kisara_app.new_login.run.failed', ['reason' => 'no_salt', 'duration_ms' => 0]);

            return null;
        }

        $stored = Cache::get(self::READ_POINT_KEY);
        $readPoint = is_int($stored) ? $stored : null;

        try {
            $step = KisaraAppNewLogin::step(
                $readPoint,
                (int) floor(microtime(true) * 1000),
                fn (int $from, int $first, int $max) => $this->client()->loginEventsOrFail($from, $first, $max),
                (int) config('nawasara-asn-portal.kisara_app.new_login.page_size', 100),
                (int) config('nawasara-asn-portal.kisara_app.new_login.max_events_per_run', 500),
            );

            $counts = $step['initialised'] ? ['new' => 0, 'notified' => 0, 'skipped_self' => 0] : $this->handle($step['events'], $salt);
        } catch (\Throwable $e) {
            Log::error('kisara_app.new_login.run.failed', [
                // Class and status only: a message could carry a Keycloak response body.
                'error' => $e::class,
                'status' => $e->getCode(),
                'duration_ms' => $this->since($started),
            ]);

            return null;
        }

        if ($step['read_point'] !== $readPoint) {
            try {
                Cache::forever(self::READ_POINT_KEY, $step['read_point']);
            } catch (\Throwable $e) {
                // Notices already went out; the next run re-reads these
                // events, finds them known and sends nothing twice.
                Log::error('kisara_app.new_login.run.failed', [
                    'reason' => 'read_point_not_stored',
                    'error' => $e::class,
                    'duration_ms' => $this->since($started),
                ]);

                return null;
            }
        }

        if ($step['initialised']) {
            Log::warning('kisara_app.new_login.read_point_initialised', ['read_point' => $step['read_point']]);
        }

        $summary = [
            'read' => $step['read'],
            'new' => $counts['new'],
            'notified' => $counts['notified'],
            'skipped_self' => $counts['skipped_self'],
            'capped' => $step['capped'],
            'duration_ms' => $this->since($started),
        ];

        if ($step['capped']) {
            Log::warning('kisara_app.new_login.run.capped', ['read' => $step['read']]);
        }
        Log::info('kisara_app.new_login.run.completed', $summary);

        return $summary;
    }

    /**
     * @param  list<array{sub: string, client_id: string, session_id: ?string, ip: string, time_ms: int}>  $events
     * @return array{new: int, notified: int, skipped_self: int}
     */
    private function handle(array $events, string $salt): array
    {
        $counts = ['new' => 0, 'notified' => 0, 'skipped_self' => 0];
        if ($events === []) {
            return $counts;
        }

        $subs = array_values(array_unique(array_column($events, 'sub')));
        $windowDays = (int) config('nawasara-asn-portal.kisara_app.new_login.window_days', 90);
        $known = $this->knownOf($subs);
        $devices = $this->deviceSessionsOf($subs);
        $appNames = null;

        foreach (KisaraAppNewLogin::classify($events, $known, $salt, $windowDays, (int) floor(microtime(true) * 1000)) as $event) {
            // Stored in the app timezone, like now() used by the prune.
            $seenAt = Carbon::createFromTimestampMs($event['time_ms'])->setTimezone(config('app.timezone'));

            if (! $event['new']) {
                $this->combo($event)->where('last_seen_at', '<', $seenAt)->update(['last_seen_at' => $seenAt]);

                continue;
            }

            // Insert, or revive a row older than the window that the prune
            // has not removed yet.
            $inserted = KnownLogin::query()->insertOrIgnore([
                'sub' => $event['sub'],
                'client_id' => $event['client_id'],
                'network_key' => $event['network_key'],
                'first_seen_at' => $seenAt,
                'last_seen_at' => $seenAt,
            ]);
            if ($inserted === 0) {
                $this->combo($event)->update(['first_seen_at' => $seenAt, 'last_seen_at' => $seenAt]);
            }
            $counts['new']++;

            $decision = KisaraAppNewLogin::recipients($event['session_id'], $devices[$event['sub']] ?? []);
            if ($decision === 'self_only') {
                $counts['skipped_self']++;
            }
            if ($decision !== 'notify') {
                continue;
            }

            $appNames ??= $this->appNames();
            $place = $this->locator->place($event['ip']);
            $notice = KisaraAppNewLogin::notice(
                $appNames[$event['client_id']] ?? $event['client_id'],
                $place['label'] ?? null,
                $event['time_ms'],
                $event['session_id'],
            );

            $row = $this->notifier->send($event['sub'], KisaraAppNewLogin::TOPIC, $notice['title'], $notice['body'], $notice['data'], $event['session_id']);
            $counts['notified']++;

            Log::info('kisara_app.new_login.notified', [
                'sub' => $event['sub'],
                'client_id' => $event['client_id'],
                'notification_id' => $row?->id,
            ]);
        }

        return $counts;
    }

    /**
     * @param  list<string>  $subs
     * @return array<string, int>  comboKey => last seen, epoch ms
     */
    private function knownOf(array $subs): array
    {
        $known = [];
        foreach (KnownLogin::query()->whereIn('sub', $subs)->get(['sub', 'client_id', 'network_key', 'last_seen_at']) as $row) {
            $known[KisaraAppNewLogin::comboKey($row->sub, $row->client_id, $row->network_key)] = $row->last_seen_at->getTimestampMs();
        }

        return $known;
    }

    /**
     * @param  list<string>  $subs
     * @return array<string, list<?string>>  sub => keycloak_session_id of each active device
     */
    private function deviceSessionsOf(array $subs): array
    {
        $devices = [];
        foreach (Device::query()->whereIn('sub', $subs)->whereNull('revoked_at')->get(['sub', 'keycloak_session_id']) as $device) {
            $devices[$device->sub][] = $device->keycloak_session_id;
        }

        return $devices;
    }

    /** @param array{sub: string, client_id: string, network_key: string} $event */
    private function combo(array $event): Builder
    {
        return KnownLogin::query()
            ->where('sub', $event['sub'])
            ->where('client_id', $event['client_id'])
            ->where('network_key', $event['network_key']);
    }

    /** @return array<string, string> Keycloak client id => catalog name; empty when the catalog cannot be read */
    private function appNames(): array
    {
        try {
            return $this->directory->appNames();
        } catch (\Throwable $e) {
            Log::warning('kisara_app.new_login.app_names_failed', ['error' => $e::class]);

            return [];
        }
    }

    /** Same realm and Vault group as KeycloakDirectory::client(). */
    private function client(): LoginEventClient
    {
        $client = new LoginEventClient();
        $realm = config('nawasara-asn-portal.keycloak.realm');

        if (is_string($realm) && $realm !== '') {
            $client = $client->forRealm($realm, config('nawasara-asn-portal.keycloak.vault_group') ?: null);
        }

        return $client;
    }

    private function since(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
