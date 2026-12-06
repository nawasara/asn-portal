<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\KisaraAppNewLogin;
use Nawasara\AsnPortal\Support\KisaraAppSecurityAck;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules behind the new sign-in detector (FR-14, D-08 a) and
 * POST /kisara-app/notifications/{id}/ack.
 */
class KisaraAppNewLoginLogicTest extends TestCase
{
    private const SALT = 'test-salt';

    private const SUB = '11111111-1111-4111-8111-111111111111';

    // --- network prefix and key -------------------------------------------

    public function test_ipv4_prefix_is_the_slash_24(): void
    {
        $this->assertSame('v4:203.0.113.0/24', KisaraAppNewLogin::networkPrefix('203.0.113.45'));
        $this->assertSame(
            KisaraAppNewLogin::networkKey('203.0.113.45', self::SALT),
            KisaraAppNewLogin::networkKey('203.0.113.200', self::SALT),
        );
        $this->assertNotSame(
            KisaraAppNewLogin::networkKey('203.0.113.45', self::SALT),
            KisaraAppNewLogin::networkKey('203.0.114.45', self::SALT),
        );
    }

    public function test_ipv6_prefix_is_the_slash_48(): void
    {
        $this->assertSame('v6:2001:db8:abcd::/48', KisaraAppNewLogin::networkPrefix('2001:db8:abcd:12::1'));
        $this->assertSame(
            KisaraAppNewLogin::networkKey('2001:db8:abcd:12::1', self::SALT),
            KisaraAppNewLogin::networkKey('2001:db8:abcd:ffff:1:2:3:4', self::SALT),
        );
        $this->assertNotSame(
            KisaraAppNewLogin::networkKey('2001:db8:abcd::1', self::SALT),
            KisaraAppNewLogin::networkKey('2001:db8:abce::1', self::SALT),
        );
    }

    public function test_ipv4_mapped_ipv6_counts_as_the_ipv4_network(): void
    {
        $this->assertSame('v4:203.0.113.0/24', KisaraAppNewLogin::networkPrefix('::ffff:203.0.113.9'));
    }

    public function test_invalid_address_has_no_prefix_or_key(): void
    {
        $this->assertNull(KisaraAppNewLogin::networkPrefix('not-an-ip'));
        $this->assertNull(KisaraAppNewLogin::networkPrefix(''));
        $this->assertNull(KisaraAppNewLogin::networkKey('300.1.1.1', self::SALT));
    }

    public function test_key_is_64_hex_without_the_address_and_depends_on_the_salt(): void
    {
        $key = KisaraAppNewLogin::networkKey('203.0.113.45', self::SALT);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        $this->assertStringNotContainsString('203.0.113', $key);
        $this->assertNotSame($key, KisaraAppNewLogin::networkKey('203.0.113.45', 'other-salt'));
    }

    public function test_empty_salt_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        KisaraAppNewLogin::networkKey('203.0.113.45', '');
    }

    // --- event normalising ----------------------------------------------------

    public function test_normalise_keeps_login_events_with_user_client_and_address(): void
    {
        $event = KisaraAppNewLogin::normalise($this->rawEvent(1000));

        $this->assertSame([
            'sub' => self::SUB,
            'client_id' => 'kisara-mail',
            'session_id' => 'sess-1',
            'ip' => '203.0.113.45',
            'time_ms' => 1000,
        ], $event);
    }

    public function test_normalise_drops_other_types_and_incomplete_events(): void
    {
        $this->assertNull(KisaraAppNewLogin::normalise(['type' => 'LOGOUT'] + $this->rawEvent(1000)));
        $this->assertNull(KisaraAppNewLogin::normalise(['userId' => null] + $this->rawEvent(1000)));
        $this->assertNull(KisaraAppNewLogin::normalise(['clientId' => ''] + $this->rawEvent(1000)));
        $this->assertNull(KisaraAppNewLogin::normalise(['ipAddress' => 'unknown'] + $this->rawEvent(1000)));
        $this->assertNull(KisaraAppNewLogin::normalise(['time' => 'x'] + $this->rawEvent(1000)));
    }

    // --- read point -------------------------------------------------------------

    public function test_first_run_initialises_the_read_point_to_now_without_reading(): void
    {
        $called = false;
        $step = KisaraAppNewLogin::step(null, 5_000, function () use (&$called) {
            $called = true;

            return [];
        }, 100, 500);

        $this->assertFalse($called, 'history must not be replayed');
        $this->assertTrue($step['initialised']);
        $this->assertSame(5_000, $step['read_point']);
        $this->assertSame([], $step['events']);
    }

    public function test_unreachable_keycloak_propagates_so_the_read_point_is_not_advanced(): void
    {
        $this->expectException(\RuntimeException::class);

        KisaraAppNewLogin::step(1_000, 5_000, function () {
            throw new \RuntimeException('unreachable', 0);
        }, 100, 500);
    }

    public function test_a_failing_later_page_also_propagates(): void
    {
        $pages = 0;

        try {
            KisaraAppNewLogin::step(1_000, 5_000, function (int $from, int $first, int $max) use (&$pages) {
                if (++$pages === 2) {
                    throw new \RuntimeException('HTTP 503', 503);
                }

                return array_map(fn ($i) => $this->rawEvent(1_000 + $i), range(1, $max));
            }, 2, 10);
            $this->fail('expected the failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame(503, $e->getCode());
        }
    }

    public function test_reads_pages_from_the_read_point_and_advances_to_the_newest_event(): void
    {
        $calls = [];
        $step = KisaraAppNewLogin::step(1_000, 9_000, function (int $from, int $first, int $max) use (&$calls) {
            $calls[] = [$from, $first, $max];

            return match ($first) {
                0 => [$this->rawEvent(1_200), $this->rawEvent(1_100)],
                2 => [$this->rawEvent(1_300)],
                default => [],
            };
        }, 2, 500);

        $this->assertSame([[1_000, 0, 2], [1_000, 2, 2]], $calls);
        $this->assertFalse($step['initialised']);
        $this->assertSame(1_300, $step['read_point']);
        $this->assertSame(3, $step['read']);
        $this->assertSame([1_100, 1_200, 1_300], array_column($step['events'], 'time_ms'), 'oldest first');
        $this->assertFalse($step['capped']);
    }

    public function test_reading_stops_at_the_per_run_cap_and_resumes_from_the_last_event(): void
    {
        $step = KisaraAppNewLogin::step(1_000, 9_000, function (int $from, int $first, int $max) {
            return array_map(fn ($i) => $this->rawEvent(1_000 + $first + $i), range(1, $max));
        }, 2, 5);

        $this->assertSame(5, $step['read']);
        $this->assertTrue($step['capped']);
        $this->assertSame(1_005, $step['read_point']);
    }

    public function test_no_events_keeps_the_read_point(): void
    {
        $step = KisaraAppNewLogin::step(1_000, 9_000, fn () => [], 100, 500);

        $this->assertSame(1_000, $step['read_point']);
        $this->assertSame(0, $step['read']);
    }

    // --- new vs known ---------------------------------------------------------

    public function test_unknown_combination_is_new_and_a_repeat_in_the_same_batch_is_known(): void
    {
        $events = [$this->event('kisara-mail', '203.0.113.5', 1_000), $this->event('kisara-mail', '203.0.113.99', 2_000)];

        $result = KisaraAppNewLogin::classify($events, [], self::SALT, 90, 10_000);

        $this->assertSame([true, false], array_column($result, 'new'));
        $this->assertSame($result[0]['network_key'], $result[1]['network_key']);
    }

    public function test_recently_seen_combination_is_known(): void
    {
        $event = $this->event('kisara-mail', '203.0.113.5', 10_000);
        $known = [KisaraAppNewLogin::comboKey(self::SUB, 'kisara-mail', KisaraAppNewLogin::networkKey('203.0.113.5', self::SALT)) => 9_000];

        $result = KisaraAppNewLogin::classify([$event], $known, self::SALT, 90, 10_000);

        $this->assertFalse($result[0]['new']);
    }

    public function test_combination_not_seen_within_the_window_is_new_again(): void
    {
        $day = 86_400_000;
        $now = 200 * $day;
        $event = $this->event('kisara-mail', '203.0.113.5', $now);
        $known = [KisaraAppNewLogin::comboKey(self::SUB, 'kisara-mail', KisaraAppNewLogin::networkKey('203.0.113.5', self::SALT)) => $now - 91 * $day];

        $this->assertTrue(KisaraAppNewLogin::classify([$event], $known, self::SALT, 90, $now)[0]['new']);
    }

    public function test_same_network_on_another_app_or_another_network_is_new(): void
    {
        $known = [KisaraAppNewLogin::comboKey(self::SUB, 'kisara-mail', KisaraAppNewLogin::networkKey('203.0.113.5', self::SALT)) => 9_000];

        $result = KisaraAppNewLogin::classify([
            $this->event('kisara-workspace', '203.0.113.5', 10_000),
            $this->event('kisara-mail', '198.51.100.5', 10_000),
        ], $known, self::SALT, 90, 10_000);

        $this->assertSame([true, true], array_column($result, 'new'));
    }

    public function test_event_with_unusable_address_is_dropped(): void
    {
        $this->assertSame([], KisaraAppNewLogin::classify([$this->event('kisara-mail', 'nope', 1)], [], self::SALT, 90, 10));
    }

    // --- recipients --------------------------------------------------------------

    public function test_no_active_device_means_no_notice(): void
    {
        $this->assertSame('no_device', KisaraAppNewLogin::recipients('sess-1', []));
    }

    public function test_the_session_that_signed_in_is_skipped(): void
    {
        $this->assertSame('self_only', KisaraAppNewLogin::recipients('sess-1', ['sess-1']));
        $this->assertSame('notify', KisaraAppNewLogin::recipients('sess-1', ['sess-1', 'sess-2']));
        $this->assertSame('notify', KisaraAppNewLogin::recipients('sess-1', [null]));
        $this->assertSame('notify', KisaraAppNewLogin::recipients(null, ['sess-1']));
    }

    // --- notice text ------------------------------------------------------------

    public function test_notice_names_app_place_and_time_but_never_the_address(): void
    {
        // 2026-12-04 07:05 UTC = 14.05 WIB
        $at = (new \DateTimeImmutable('2026-12-04T07:05:00Z'))->getTimestamp() * 1000;

        $notice = KisaraAppNewLogin::notice('Kisara Mail', 'sekitar Surabaya', $at, 'sess-1');

        $this->assertSame('Akun Anda dipakai masuk', $notice['title']);
        $this->assertStringContainsString('Kisara Mail', $notice['body']);
        $this->assertStringContainsString('sekitar Surabaya', $notice['body']);
        $this->assertStringContainsString('14.05 WIB', $notice['body']);
        $this->assertSame(['type' => 'session', 'id' => 'sess-1', 'session_id' => 'sess-1'], $notice['data']);
    }

    public function test_notice_without_a_place_says_so(): void
    {
        $notice = KisaraAppNewLogin::notice('Kisara Mail', null, 0, null);

        $this->assertStringContainsString('lokasi tidak diketahui', $notice['body']);
        $this->assertSame(['type' => 'session'], $notice['data']);
    }

    // --- ack ---------------------------------------------------------------------

    public function test_ack_accepts_mine_and_not_mine(): void
    {
        $this->assertNull(KisaraAppSecurityAck::validate(['answer' => 'mine']));
        $this->assertNull(KisaraAppSecurityAck::validate(['answer' => 'not_mine']));
    }

    public function test_ack_rejects_missing_unknown_or_extra_input(): void
    {
        $this->assertSame('invalid_answer', KisaraAppSecurityAck::validate([])['code']);
        $this->assertSame('invalid_answer', KisaraAppSecurityAck::validate(['answer' => 'maybe'])['code']);
        $this->assertSame('invalid_answer', KisaraAppSecurityAck::validate(['answer' => true])['code']);
        $this->assertSame('unknown_field', KisaraAppSecurityAck::validate(['answer' => 'mine', 'note' => 'x'])['code']);
    }

    public function test_only_security_notices_can_be_acked(): void
    {
        $this->assertTrue(KisaraAppSecurityAck::ackable('security.new_login'));
        $this->assertTrue(KisaraAppSecurityAck::ackable('security.credential_changed'));
        $this->assertFalse(KisaraAppSecurityAck::ackable('announcement'));
        $this->assertFalse(KisaraAppSecurityAck::ackable('mail.new:budi@ponorogo.go.id'));
        $this->assertFalse(KisaraAppSecurityAck::ackable('security'));
    }

    // --- helpers -----------------------------------------------------------------

    /** @return array<string, mixed> Keycloak admin events API shape */
    private function rawEvent(int $time): array
    {
        return [
            'time' => $time,
            'type' => 'LOGIN',
            'realmId' => 'realm-id',
            'clientId' => 'kisara-mail',
            'userId' => self::SUB,
            'sessionId' => 'sess-1',
            'ipAddress' => '203.0.113.45',
            'details' => ['username' => 'someone'],
        ];
    }

    // --- stored read point ------------------------------------------------

    public function test_stored_read_point_accepts_the_string_the_redis_store_returns(): void
    {
        // Laravel's redis cache store keeps numbers unserialized, so an int
        // written with Cache::forever() comes back as a string of digits.
        $this->assertSame(1_796_522_520_940, KisaraAppNewLogin::storedReadPoint('1796522520940'));
        $this->assertSame(1_796_522_520_940, KisaraAppNewLogin::storedReadPoint(1_796_522_520_940));
    }

    public function test_stored_read_point_rejects_anything_else(): void
    {
        foreach ([null, false, '', 'abc', '12a', '-5', '0', 0, -5, 1.5, '1.5', ' 12', "12\n", []] as $value) {
            $this->assertNull(KisaraAppNewLogin::storedReadPoint($value), var_export($value, true));
        }
    }

    public function test_detector_reads_the_stored_read_point_through_the_parser(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__).'/src/Services/KisaraApp/NewLoginDetector.php');

        $this->assertStringContainsString('KisaraAppNewLogin::storedReadPoint(Cache::get(self::READ_POINT_KEY))', $source);
    }

    /** @return array{sub: string, client_id: string, session_id: ?string, ip: string, time_ms: int} */
    private function event(string $client, string $ip, int $time): array
    {
        return ['sub' => self::SUB, 'client_id' => $client, 'session_id' => 'sess-1', 'ip' => $ip, 'time_ms' => $time];
    }
}
