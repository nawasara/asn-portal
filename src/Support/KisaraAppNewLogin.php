<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Pure rules of the new sign-in detector (FR-14, D-08 a). No framework, so
 * the read point, the "new vs known" decision and the notice text are tested
 * without Keycloak or a database. NewLoginDetector does the I/O around them.
 *
 * "A new device" is a (client, network) pair the account has not used in
 * the window (90 days): Keycloak events carry no user agent (D-08), so the
 * network stands in for the device.
 */
final class KisaraAppNewLogin
{
    public const TOPIC = 'security.new_login';

    public const TITLE = 'Akun Anda dipakai masuk';

    private const DAY_MS = 86_400_000;

    /**
     * The network an address belongs to: the IPv4 /24 or the IPv6 /48, as a
     * canonical string. An IPv4-mapped IPv6 address counts as its IPv4
     * network. Null for anything that is not an IP address.
     */
    public static function networkPrefix(string $ip): ?string
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : @inet_pton($ip);
        if ($bin === false) {
            return null;
        }

        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            $bin = substr($bin, 12);
        }

        if (strlen($bin) === 4) {
            return 'v4:'.inet_ntop(substr($bin, 0, 3)."\0").'/24';
        }

        return 'v6:'.inet_ntop(substr($bin, 0, 6).str_repeat("\0", 10)).'/48';
    }

    /**
     * What is stored instead of the address: HMAC-SHA256 of the network
     * prefix keyed with an app secret. Without the secret the 2^24 IPv4
     * prefixes could be hashed in seconds and the table read back as
     * networks, so an empty salt is refused.
     *
     * @throws \InvalidArgumentException  empty salt
     */
    public static function networkKey(string $ip, string $salt): ?string
    {
        if ($salt === '') {
            throw new \InvalidArgumentException('A non-empty salt is required for the network key.');
        }

        $prefix = self::networkPrefix($ip);

        return $prefix === null ? null : hash_hmac('sha256', $prefix, $salt);
    }

    /**
     * A Keycloak admin event reduced to what the detector uses, or null when
     * it is not a usable LOGIN (other type, no user, client, address or time).
     *
     * @param  array<string, mixed>  $raw
     * @return array{sub: string, client_id: string, session_id: ?string, ip: string, time_ms: int}|null
     */
    public static function normalise(array $raw): ?array
    {
        $sub = $raw['userId'] ?? null;
        $client = $raw['clientId'] ?? null;
        $ip = $raw['ipAddress'] ?? null;
        $time = $raw['time'] ?? null;
        $session = $raw['sessionId'] ?? null;

        if (($raw['type'] ?? null) !== 'LOGIN'
            || ! is_string($sub) || $sub === ''
            || ! is_string($client) || $client === ''
            || ! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false
            || ! is_int($time)) {
            return null;
        }

        return [
            'sub' => $sub,
            'client_id' => $client,
            'session_id' => is_string($session) && $session !== '' ? $session : null,
            'ip' => $ip,
            'time_ms' => $time,
        ];
    }

    /**
     * The read point as stored in the cache, or null when there is none.
     *
     * Laravel's redis cache store keeps numbers unserialized, so the int
     * written by Cache::forever() comes back as a string of digits. Reading
     * only ints treated every run as the first one: the read point was reset
     * to "now" every 30 s and no sign-in was ever read.
     */
    public static function storedReadPoint(mixed $stored): ?int
    {
        if (is_int($stored)) {
            return $stored > 0 ? $stored : null;
        }

        if (is_string($stored) && preg_match('/^[1-9]\d{0,18}\z/', $stored) === 1) {
            $value = filter_var($stored, FILTER_VALIDATE_INT);

            return $value === false ? null : $value;
        }

        return null;
    }

    /**
     * One run's read. `$readPoint` is the stored epoch-ms or null when none
     * is stored: then the read point becomes `$nowMs` and nothing is read,
     * so a first run (or a lost cache) does not replay history at everyone.
     *
     * `$fetch($fromMs, $first, $max)` returns one page of raw events, oldest
     * first, and throws when Keycloak cannot be read. The exception is not
     * caught here: the caller must not store a read point from a failed run.
     *
     * The new read point is the newest event's time. Keycloak's dateFrom is
     * inclusive, so that event is read again next run and is then "known".
     *
     * @param  callable(int, int, int): array<int, mixed>  $fetch
     * @return array{initialised: bool, read_point: int, read: int, capped: bool, events: list<array{sub: string, client_id: string, session_id: ?string, ip: string, time_ms: int}>}
     */
    public static function step(?int $readPoint, int $nowMs, callable $fetch, int $pageSize, int $maxEvents): array
    {
        if ($readPoint === null) {
            return ['initialised' => true, 'read_point' => $nowMs, 'read' => 0, 'capped' => false, 'events' => []];
        }

        $pageSize = max(1, $pageSize);
        $maxEvents = max(1, $maxEvents);
        $raw = [];

        while (count($raw) < $maxEvents) {
            $want = min($pageSize, $maxEvents - count($raw));
            $page = array_values(array_filter((array) $fetch($readPoint, count($raw), $want), 'is_array'));
            array_push($raw, ...$page);

            if (count($page) < $want) {
                break;
            }
        }

        $events = [];
        $newest = $readPoint;
        foreach ($raw as $item) {
            if (is_int($item['time'] ?? null)) {
                $newest = max($newest, $item['time']);
            }
            if (($event = self::normalise($item)) !== null) {
                $events[] = $event;
            }
        }

        // Sorted here as well: an older Keycloak that ignores `direction`
        // answers newest first.
        usort($events, fn (array $a, array $b) => $a['time_ms'] <=> $b['time_ms']);

        return [
            'initialised' => false,
            'read_point' => $newest,
            'read' => count($raw),
            'capped' => count($raw) >= $maxEvents,
            'events' => $events,
        ];
    }

    public static function comboKey(string $sub, string $clientId, string $networkKey): string
    {
        return $sub."\n".$clientId."\n".$networkKey;
    }

    /**
     * Mark each event new or known. `$known` maps comboKey => last seen
     * (epoch ms) for the rows already stored. A combination last seen before
     * the window is new again (the daily prune may not have removed it yet).
     * A repeat inside the batch is known: one notice per combination.
     * Events whose address gives no network key are dropped.
     *
     * @param  list<array{sub: string, client_id: string, session_id: ?string, ip: string, time_ms: int}>  $events  oldest first
     * @param  array<string, int>  $known
     * @return list<array{sub: string, client_id: string, session_id: ?string, ip: string, time_ms: int, network_key: string, new: bool}>
     */
    public static function classify(array $events, array $known, string $salt, int $windowDays, int $nowMs): array
    {
        $cutoff = $nowMs - max(1, $windowDays) * self::DAY_MS;
        $out = [];

        foreach ($events as $event) {
            $networkKey = self::networkKey($event['ip'], $salt);
            if ($networkKey === null) {
                continue;
            }

            $combo = self::comboKey($event['sub'], $event['client_id'], $networkKey);
            $lastSeen = $known[$combo] ?? null;

            $out[] = $event + ['network_key' => $networkKey, 'new' => $lastSeen === null || $lastSeen < $cutoff];
            $known[$combo] = max($lastSeen ?? 0, $event['time_ms']);
        }

        return $out;
    }

    /**
     * Who hears about a new sign-in. `$deviceSessions` are the
     * keycloak_session_id of the account's active devices (null = unknown).
     * The device whose session made the sign-in is skipped; if it is the
     * only one, there is no one to tell.
     *
     * @param  list<?string>  $deviceSessions
     * @return 'notify'|'no_device'|'self_only'
     */
    public static function recipients(?string $sessionId, array $deviceSessions): string
    {
        if ($deviceSessions === []) {
            return 'no_device';
        }

        if ($sessionId === null) {
            return 'notify';
        }

        foreach ($deviceSessions as $session) {
            if ($session !== $sessionId) {
                return 'notify';
            }
        }

        return 'self_only';
    }

    /**
     * Notice text and deep-link data. The place is IpLocator's label (an
     * approximate place, never the address); the time is shown in WIB.
     *
     * @return array{title: string, body: string, data: array<string, string>}
     */
    public static function notice(string $app, ?string $place, int $timeMs, ?string $sessionId): array
    {
        $at = (new \DateTimeImmutable('@'.intdiv($timeMs, 1000)))->setTimezone(new \DateTimeZone('Asia/Jakarta'));
        $where = $place !== null && $place !== '' ? $place : 'lokasi tidak diketahui';

        $data = ['type' => 'session'];
        if ($sessionId !== null) {
            $data['id'] = $sessionId;
            $data['session_id'] = $sessionId;
        }

        return [
            'title' => self::TITLE,
            'body' => "Masuk ke {$app} dari {$where}, pukul {$at->format('H.i')} WIB. Bukan Anda? Buka untuk memeriksa sesi.",
            'data' => $data,
        ];
    }
}
