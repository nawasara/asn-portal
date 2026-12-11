<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\LoginApprovalCleanup;
use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Nawasara\AsnPortal\Support\KisaraAppLoginApprovalView as View;
use Nawasara\AsnPortal\Support\KisaraAppPushPayload;
use Nawasara\AsnPortal\Support\KisaraAppSettingsRules;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Sign-in approval in the Kisara app (FR-27, D-16, NFR-S12/S13/O05): number
 * matching, the state machine, the push-bombing pause, the resend limit, who
 * is offered the approval, and what the app, Keycloak and the admin see.
 */
class KisaraAppLoginApprovalLogicTest extends TestCase
{
    private const NOW = 1_800_000_000;

    // --- number and choices (NFR-S13) ------------------------------------

    public function test_challenge_has_a_two_digit_number_and_three_distinct_choices(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $c = Rules::challenge();
            $this->assertGreaterThanOrEqual(10, $c['number']);
            $this->assertLessThanOrEqual(99, $c['number']);
            $this->assertCount(3, $c['choices']);
            $this->assertCount(3, array_unique($c['choices']), 'decoys differ from the number and from each other');
            $this->assertContains($c['number'], $c['choices']);
            foreach ($c['choices'] as $choice) {
                $this->assertIsInt($choice);
                $this->assertGreaterThanOrEqual(10, $choice);
                $this->assertLessThanOrEqual(99, $choice);
            }
        }
    }

    public function test_decoys_stay_distinct_when_the_random_source_repeats_itself(): void
    {
        // A source that keeps answering the same value first must not yield a duplicate choice.
        $values = [42, 42, 42, 17, 42, 17, 63, 0, 1, 2, 0, 1];
        $rand = function (int $min, int $max) use (&$values): int {
            $v = array_shift($values) ?? $min;

            return max($min, min($max, $v));
        };

        $c = Rules::challenge($rand);

        $this->assertSame(42, $c['number']);
        $this->assertEqualsCanonicalizing([42, 17, 63], $c['choices']);
    }

    public function test_numbers_come_from_the_csprng(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../src/Support/KisaraAppLoginApproval.php');
        $this->assertStringContainsString('random_int', $source);
        $this->assertDoesNotMatchRegularExpression('/\b(mt_rand|rand|shuffle|array_rand)\s*\(/', $source);
    }

    // --- state machine ----------------------------------------------------

    public function test_pending_may_end_in_any_final_state(): void
    {
        foreach ([Rules::APPROVED, Rules::DENIED, Rules::EXPIRED, Rules::CANCELLED] as $to) {
            $this->assertTrue(Rules::canTransition(Rules::PENDING, $to), $to);
        }
    }

    public function test_a_finished_request_never_changes_again(): void
    {
        foreach ([Rules::APPROVED, Rules::DENIED, Rules::EXPIRED, Rules::CANCELLED] as $from) {
            foreach (Rules::STATUSES as $to) {
                $this->assertFalse(Rules::canTransition($from, $to), "{$from} -> {$to}");
            }
        }
        $this->assertFalse(Rules::canTransition(Rules::PENDING, Rules::PENDING));
        $this->assertFalse(Rules::canTransition(Rules::PENDING, 'unknown'));
    }

    public function test_pending_past_its_120_seconds_reads_as_expired(): void
    {
        $this->assertSame(120, Rules::TTL_SECONDS);
        $expires = self::NOW + 120;
        $this->assertSame(Rules::PENDING, Rules::effectiveStatus(Rules::PENDING, $expires, self::NOW + 119));
        $this->assertSame(Rules::EXPIRED, Rules::effectiveStatus(Rules::PENDING, $expires, self::NOW + 120));
        $this->assertSame(Rules::APPROVED, Rules::effectiveStatus(Rules::APPROVED, $expires, self::NOW + 999), 'final states stay');
    }

    // --- the ASN's answer ---------------------------------------------------

    public function test_right_number_approves(): void
    {
        $this->assertSame(['status' => Rules::APPROVED, 'reason' => null], Rules::resolveAnswer('approve', 42, 42));
    }

    public function test_wrong_or_missing_number_denies_as_wrong_number(): void
    {
        $denied = ['status' => Rules::DENIED, 'reason' => Rules::WRONG_NUMBER];
        $this->assertSame($denied, Rules::resolveAnswer('approve', 42, 17));
        $this->assertSame($denied, Rules::resolveAnswer('approve', 42, null));
    }

    public function test_not_me_denies_whatever_number_is_sent(): void
    {
        $denied = ['status' => Rules::DENIED, 'reason' => Rules::NOT_ME];
        $this->assertSame($denied, Rules::resolveAnswer('not_me', 42, 42));
        $this->assertSame($denied, Rules::resolveAnswer('not_me', 42, null));
    }

    // --- pause after 3 denials in an hour (D-16) --------------------------

    public function test_three_denials_within_an_hour_pause_for_an_hour_from_the_third(): void
    {
        $denials = [self::NOW - 1800, self::NOW - 900, self::NOW - 60];

        $this->assertSame(self::NOW - 60 + 3600, Rules::pausedUntil($denials, self::NOW));
    }

    public function test_two_denials_do_not_pause(): void
    {
        $this->assertNull(Rules::pausedUntil([self::NOW - 100, self::NOW - 50], self::NOW));
    }

    public function test_three_denials_spread_over_more_than_an_hour_do_not_pause(): void
    {
        $this->assertNull(Rules::pausedUntil([self::NOW - 3700, self::NOW - 1800, self::NOW - 10], self::NOW));
    }

    public function test_pause_ends_an_hour_after_it_started(): void
    {
        $denials = [self::NOW - 4000, self::NOW - 3900, self::NOW - 3800];

        $this->assertNull(Rules::pausedUntil($denials, self::NOW), 'started at NOW-3800, ended at NOW-200');
    }

    public function test_denials_during_a_pause_do_not_extend_it(): void
    {
        // Pause from NOW-3000 to NOW+600; a late answer to an old request at NOW-100 does not restart it.
        $denials = [self::NOW - 3200, self::NOW - 3100, self::NOW - 3000, self::NOW - 100];

        $this->assertSame(self::NOW - 3000 + 3600, Rules::pausedUntil($denials, self::NOW));
    }

    public function test_input_order_does_not_matter(): void
    {
        $this->assertSame(self::NOW - 60 + 3600, Rules::pausedUntil([self::NOW - 60, self::NOW - 1800, self::NOW - 900], self::NOW));
    }

    public function test_the_denial_that_starts_a_pause_is_recognised_once(): void
    {
        $this->assertFalse(Rules::startsPause([], self::NOW));
        $this->assertFalse(Rules::startsPause([self::NOW - 100], self::NOW));
        $this->assertTrue(Rules::startsPause([self::NOW - 200, self::NOW - 100], self::NOW));
        // Already paused by the first three: the fourth does not start another (one notice only).
        $this->assertFalse(Rules::startsPause([self::NOW - 300, self::NOW - 200, self::NOW - 100], self::NOW));
    }

    // --- resend limit: 3 requests per 10 minutes ---------------------------

    public function test_a_third_request_in_ten_minutes_is_allowed_a_fourth_is_not(): void
    {
        $this->assertTrue(Rules::canCreate([self::NOW - 300, self::NOW - 200], self::NOW));
        $this->assertFalse(Rules::canCreate([self::NOW - 300, self::NOW - 200, self::NOW - 100], self::NOW));
    }

    public function test_requests_older_than_ten_minutes_do_not_count(): void
    {
        $this->assertTrue(Rules::canCreate([self::NOW - 600, self::NOW - 700, self::NOW - 100], self::NOW));
    }

    public function test_resend_retry_after_is_when_the_oldest_counted_request_leaves_the_window(): void
    {
        $this->assertSame(300, Rules::resendRetryAfter([self::NOW - 300, self::NOW - 200, self::NOW - 100], self::NOW));
    }

    // --- who is offered the approval ---------------------------------------

    /** @return array<string, mixed> */
    private function ctx(array $over = []): array
    {
        return $over + [
            'mode' => Rules::MODE_ALL,
            'in_pilot' => fn () => false,
            'reviewer' => false,
            'devices' => [['app_version_code' => 20, 'has_screen_lock' => true]],
            'min_version' => 10,
            'denials' => [],
            'created' => [],
            'now' => self::NOW,
        ];
    }

    public function test_eligible_asn_is_offered(): void
    {
        $this->assertSame(['outcome' => 'offer', 'reason' => null, 'retry_after' => null], Rules::decide($this->ctx()));
    }

    public function test_switch_off_skips_to_otp(): void
    {
        $this->assertSame(['outcome' => 'skipped', 'reason' => 'switch_off', 'retry_after' => null], Rules::decide($this->ctx(['mode' => Rules::MODE_OFF])));
        $this->assertSame('switch_off', Rules::decide($this->ctx(['mode' => 'bogus']))['reason'], 'an unknown mode is off');
    }

    public function test_pilot_mode_offers_only_to_the_pilot_group(): void
    {
        $this->assertSame('not_in_pilot', Rules::decide($this->ctx(['mode' => Rules::MODE_PILOT, 'in_pilot' => fn () => false]))['reason']);
        $this->assertSame('offer', Rules::decide($this->ctx(['mode' => Rules::MODE_PILOT, 'in_pilot' => fn () => true]))['outcome']);
    }

    public function test_pilot_membership_is_not_looked_up_unless_needed(): void
    {
        $asked = false;
        Rules::decide($this->ctx(['in_pilot' => function () use (&$asked) {
            $asked = true;

            return true;
        }]));
        $this->assertFalse($asked, 'mode all needs no access lookup');
    }

    public function test_store_reviewer_is_never_offered(): void
    {
        $this->assertSame('reviewer', Rules::decide($this->ctx(['reviewer' => true]))['reason']);
    }

    public function test_without_an_active_device_it_skips(): void
    {
        $this->assertSame('no_device', Rules::decide($this->ctx(['devices' => []]))['reason']);
    }

    public function test_old_app_versions_are_not_offered(): void
    {
        $this->assertSame('unsupported_version', Rules::decide($this->ctx(['devices' => [
            ['app_version_code' => 9, 'has_screen_lock' => true],
            ['app_version_code' => null, 'has_screen_lock' => true],
        ]]))['reason']);
    }

    public function test_phones_without_a_screen_lock_are_not_offered(): void
    {
        $this->assertSame('no_screen_lock', Rules::decide($this->ctx(['devices' => [
            ['app_version_code' => 20, 'has_screen_lock' => false],
            ['app_version_code' => 20, 'has_screen_lock' => null],
        ]]))['reason']);
    }

    public function test_one_supported_device_among_others_is_enough(): void
    {
        $this->assertSame('offer', Rules::decide($this->ctx(['devices' => [
            ['app_version_code' => 5, 'has_screen_lock' => true],
            ['app_version_code' => 20, 'has_screen_lock' => true],
        ]]))['outcome']);
    }

    public function test_supported_device_needs_version_and_lock(): void
    {
        $this->assertTrue(Rules::supportedDevice(10, true, 10));
        $this->assertFalse(Rules::supportedDevice(9, true, 10));
        $this->assertFalse(Rules::supportedDevice(null, true, 10));
        $this->assertFalse(Rules::supportedDevice(10, false, 10));
        $this->assertFalse(Rules::supportedDevice(10, null, 10));
    }

    public function test_paused_account_is_throttled_with_retry_after(): void
    {
        $d = Rules::decide($this->ctx(['denials' => [self::NOW - 300, self::NOW - 200, self::NOW - 100]]));
        $this->assertSame(['outcome' => 'throttled', 'reason' => 'paused', 'retry_after' => 3500], $d);
    }

    public function test_resend_limit_is_throttled(): void
    {
        $d = Rules::decide($this->ctx(['created' => [self::NOW - 300, self::NOW - 200, self::NOW - 100]]));
        $this->assertSame(['outcome' => 'throttled', 'reason' => 'resend_limit', 'retry_after' => 300], $d);
    }

    public function test_skip_reasons_win_over_throttling(): void
    {
        // Switch off: no lookups of the history matter, the answer is OTP (204).
        $d = Rules::decide($this->ctx(['mode' => Rules::MODE_OFF, 'denials' => [self::NOW - 3, self::NOW - 2, self::NOW - 1]]));
        $this->assertSame('skipped', $d['outcome']);
    }

    // --- who the feature covers (FR-31, /me login_approval) -----------------

    /** @return callable(): bool that records whether it was asked */
    private static function pilot(bool $answer, bool &$asked): callable
    {
        return function () use ($answer, &$asked) {
            $asked = true;

            return $answer;
        };
    }

    public function test_mode_all_covers_every_asn_without_a_pilot_lookup(): void
    {
        $asked = false;
        $this->assertTrue(Rules::covers(Rules::MODE_ALL, false, self::pilot(false, $asked)));
        $this->assertFalse($asked, 'mode all needs no access lookup');
    }

    public function test_pilot_mode_covers_only_the_pilot_group(): void
    {
        $asked = false;
        $this->assertTrue(Rules::covers(Rules::MODE_PILOT, false, self::pilot(true, $asked)));
        $this->assertTrue($asked);
        $this->assertFalse(Rules::covers(Rules::MODE_PILOT, false, self::pilot(false, $asked)));
    }

    public function test_switch_off_or_unknown_mode_covers_nobody(): void
    {
        foreach ([Rules::MODE_OFF, 'bogus', ''] as $mode) {
            $asked = false;
            $this->assertFalse(Rules::covers($mode, false, self::pilot(true, $asked)), $mode);
            $this->assertFalse($asked, 'no lookup when the switch is off');
        }
    }

    public function test_store_reviewer_is_never_covered(): void
    {
        foreach ([Rules::MODE_ALL, Rules::MODE_PILOT] as $mode) {
            $asked = false;
            $this->assertFalse(Rules::covers($mode, true, self::pilot(true, $asked)), $mode);
            $this->assertFalse($asked, 'no lookup for the reviewer');
        }
    }

    public function test_coverage_skip_reasons_match_decide(): void
    {
        $never = fn () => false;
        $this->assertSame('switch_off', Rules::coverageSkip(Rules::MODE_OFF, false, $never));
        $this->assertSame('reviewer', Rules::coverageSkip(Rules::MODE_ALL, true, $never));
        $this->assertSame('not_in_pilot', Rules::coverageSkip(Rules::MODE_PILOT, false, $never));
        $this->assertNull(Rules::coverageSkip(Rules::MODE_ALL, false, $never));

        // One rule for both: decide() and /me read coverage from the same helper.
        $rules = (string) file_get_contents(__DIR__.'/../src/Support/KisaraAppLoginApproval.php');
        $this->assertMatchesRegularExpression('#function decide\(.*?self::coverageSkip\(#s', $rules);
        $service = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/LoginApprovals.php');
        $this->assertStringContainsString('Rules::covers(', $service);
    }

    public function test_min_version_defaults_to_a_value_no_build_reaches(): void
    {
        $this->assertSame(Rules::MIN_VERSION_PLACEHOLDER, Rules::minVersion(null));
        $this->assertSame(Rules::MIN_VERSION_PLACEHOLDER, Rules::minVersion(''));
        $this->assertSame(Rules::MIN_VERSION_PLACEHOLDER, Rules::minVersion('0'));
        $this->assertSame(Rules::MIN_VERSION_PLACEHOLDER, Rules::minVersion(-3));
        $this->assertSame(7, Rules::minVersion('7'));
        $this->assertSame(7, Rules::minVersion(7));
    }

    // --- Keycloak status reads (one-time approved) ---------------------------

    public function test_keycloak_reads_approved_once_then_finished(): void
    {
        $this->assertSame(Rules::APPROVED, Rules::keycloakStatus(Rules::APPROVED, false));
        $this->assertNull(Rules::keycloakStatus(Rules::APPROVED, true), 'consumed: 404');
    }

    public function test_keycloak_sees_pending_denied_expired_and_not_cancelled(): void
    {
        $this->assertSame(Rules::PENDING, Rules::keycloakStatus(Rules::PENDING, false));
        $this->assertSame(Rules::DENIED, Rules::keycloakStatus(Rules::DENIED, false));
        $this->assertSame(Rules::EXPIRED, Rules::keycloakStatus(Rules::EXPIRED, false));
        $this->assertNull(Rules::keycloakStatus(Rules::CANCELLED, false));
    }

    // --- input of the Keycloak and app endpoints -------------------------------

    private function createInput(array $over = []): array
    {
        return $over + [
            'sub' => '0b6f1c2e-1111-4a2b-9c3d-000000000001',
            'client_id' => 'kisara-mail',
            'ip' => '203.0.113.9',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        ];
    }

    public function test_create_input_is_accepted(): void
    {
        $r = View::createInput($this->createInput());
        $this->assertNull($r['error']);
        $this->assertSame('kisara-mail', $r['data']['client_id']);
    }

    public function test_create_input_requires_sub_client_and_a_real_ip(): void
    {
        $this->assertNotNull(View::createInput($this->createInput(['sub' => '']))['error']);
        $this->assertNotNull(View::createInput($this->createInput(['sub' => str_repeat('a', 65)]))['error']);
        $this->assertNotNull(View::createInput($this->createInput(['client_id' => 'has space']))['error']);
        $this->assertNotNull(View::createInput($this->createInput(['ip' => '999.1.1.1']))['error']);
        $this->assertNotNull(View::createInput($this->createInput(['ip' => null]))['error']);
    }

    public function test_create_input_tolerates_a_missing_or_long_user_agent(): void
    {
        $this->assertNull(View::createInput($this->createInput(['user_agent' => null]))['error']);
        $r = View::createInput($this->createInput(['user_agent' => str_repeat('x', 5000)]));
        $this->assertNull($r['error']);
        $this->assertSame(512, strlen($r['data']['user_agent']));
    }

    public function test_answer_input(): void
    {
        $this->assertSame(['data' => ['answer' => 'approve', 'number' => 42], 'error' => null], View::answerInput(['answer' => 'approve', 'number' => 42]));
        $this->assertSame(['data' => ['answer' => 'approve', 'number' => 42], 'error' => null], View::answerInput(['answer' => 'approve', 'number' => '42']));
        $this->assertSame(['data' => ['answer' => 'not_me', 'number' => null], 'error' => null], View::answerInput(['answer' => 'not_me']));
        $this->assertNotNull(View::answerInput(['answer' => 'approve'])['error'], 'approve needs a number');
        $this->assertNotNull(View::answerInput(['answer' => 'approve', 'number' => 'x'])['error']);
        $this->assertNotNull(View::answerInput(['answer' => 'yes', 'number' => 42])['error']);
        $this->assertNotNull(View::answerInput(['answer' => 'approve', 'number' => 42, 'extra' => 1])['error'], 'unknown field');
    }

    // --- what the app shows ----------------------------------------------------

    public function test_user_agent_is_reduced_to_browser_and_os_families(): void
    {
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Windows'], View::parseUserAgent($this->createInput()['user_agent']));
        $this->assertSame(['browser' => 'Edge', 'os' => 'Windows'], View::parseUserAgent('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36 Edg/131.0'));
        $this->assertSame(['browser' => 'Firefox', 'os' => 'Linux'], View::parseUserAgent('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'));
        $this->assertSame(['browser' => 'Safari', 'os' => 'iOS'], View::parseUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 Version/17.5 Mobile/15E148 Safari/604.1'));
        $this->assertSame(['browser' => 'Chrome', 'os' => 'Android'], View::parseUserAgent('Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'));
        $this->assertSame(['browser' => 'Safari', 'os' => 'macOS'], View::parseUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 Version/17.5 Safari/605.1.15'));
        $this->assertSame(['browser' => null, 'os' => null], View::parseUserAgent(null));
        $this->assertSame(['browser' => null, 'os' => null], View::parseUserAgent('curl/8.0'));
    }

    public function test_pending_item_has_the_fsd_shape_and_no_number_or_ip(): void
    {
        $item = View::pendingItem([
            'id' => '01JF0000000000000000000000',
            'client_id' => 'kisara-mail',
            'browser' => 'Chrome',
            'os' => 'Windows',
            'ip_city' => 'sekitar Ponorogo',
            'choices' => [17, 42, 63],
            'number' => 42,
            'created_at' => self::NOW,
            'expires_at' => self::NOW + 120,
        ], ['kisara-mail' => ['name' => 'Kisara Mail', 'icon' => 'kisara-mail']]);

        $this->assertSame(['id', 'client_name', 'client_icon', 'browser', 'os', 'approx_city', 'created_at', 'expires_at', 'choices'], array_keys($item));
        $this->assertSame('Kisara Mail', $item['client_name']);
        $this->assertSame('kisara-mail', $item['client_icon']);
        $this->assertArrayNotHasKey('number', $item);
        $this->assertSame([17, 42, 63], $item['choices']);
        $this->assertSame('2027-01-15T08:00:00+00:00', $item['created_at']);
    }

    public function test_pending_item_falls_back_to_the_client_id_and_omits_an_unknown_icon(): void
    {
        $row = ['id' => 'x', 'client_id' => 'opd-app', 'browser' => null, 'os' => null, 'ip_city' => null, 'choices' => [1, 2, 3], 'created_at' => self::NOW, 'expires_at' => self::NOW + 120];

        $item = View::pendingItem($row, []);
        $this->assertSame('opd-app', $item['client_name']);
        $this->assertArrayNotHasKey('client_icon', $item);

        $item = View::pendingItem($row, ['opd-app' => ['name' => 'Aplikasi OPD', 'icon' => null]]);
        $this->assertSame('Aplikasi OPD', $item['client_name']);
        $this->assertArrayNotHasKey('client_icon', $item);

        $item = View::pendingItem($row, ['opd-app' => ['name' => 'Aplikasi OPD', 'icon' => '../bad icon']]);
        $this->assertArrayNotHasKey('client_icon', $item, 'only key-shaped icons');
    }

    // --- notices -----------------------------------------------------------------

    public function test_not_me_notice_advises_changing_the_password_and_links_to_devices(): void
    {
        $n = View::deniedNotice(Rules::NOT_ME, 'Kisara Mail');
        $this->assertStringContainsString('SIMAS Hebat', $n['body']);
        $this->assertStringContainsString('Perangkat', $n['body']);
        $this->assertSame(['type' => 'devices'], $n['data']);
        $this->assertFalse(KisaraAppPushPayload::hasPersonalData($n['title'].$n['body']));
    }

    public function test_wrong_number_notice_is_a_security_notice_too(): void
    {
        $n = View::deniedNotice(Rules::WRONG_NUMBER, 'Kisara Mail');
        $this->assertStringContainsString('Angka', $n['title']);
        $this->assertStringContainsString('SIMAS Hebat', $n['body']);
        $this->assertSame(['type' => 'devices'], $n['data']);
    }

    public function test_pause_notice(): void
    {
        $n = View::pauseNotice();
        $this->assertStringContainsString(Rules::PAUSE_DENIALS.' permintaan', $n['body']);
        $this->assertStringContainsString('1 jam', $n['body']);
        $this->assertStringContainsString('SIMAS Hebat', $n['body']);
    }

    public function test_notices_go_to_an_always_on_security_topic(): void
    {
        $this->assertSame('security', NotificationTopics::channelFor(Rules::TOPIC));
        $this->assertTrue(NotificationTopics::pushEnabled(Rules::TOPIC, false), 'cannot be switched off');
    }

    public function test_approval_push_carries_type_and_id_only(): void
    {
        $push = View::approvalPush('01JF0000000000000000000000');
        $this->assertSame(['type' => 'login.approval', 'id' => '01JF0000000000000000000000'], $push['data']);
        $this->assertFalse(KisaraAppPushPayload::hasPersonalData($push['title'].$push['body']));
    }

    // --- admin switch -----------------------------------------------------------

    public function test_switch_is_off_by_default_and_reads_only_known_modes(): void
    {
        $this->assertSame('off', KisaraAppSettingsRules::resolve([], [])[KisaraAppSettingsRules::LOGIN_APPROVAL]['value']);
        $this->assertSame('pilot', KisaraAppSettingsRules::resolve(['login_approval' => 'pilot'], [])['login_approval']['value']);
        $this->assertSame('database', KisaraAppSettingsRules::resolve(['login_approval' => 'all'], [])['login_approval']['source']);
        $this->assertSame('off', KisaraAppSettingsRules::resolve(['login_approval' => 'ALL'], [])['login_approval']['value'], 'a stray value never turns it on');
        $this->assertSame(['off', 'pilot', 'all'], KisaraAppSettingsRules::LOGIN_APPROVAL_MODES);
        $this->assertNull(KisaraAppSettingsRules::parseLoginApprovalMode('1'));
    }

    public function test_pilot_group_is_an_access_app(): void
    {
        $config = (string) file_get_contents(__DIR__.'/../config/nawasara-asn-portal.php');
        $this->assertStringContainsString("'".Rules::PILOT_APP."' => [", $config);
        $this->assertSame('kisara-app-login-approval', Rules::PILOT_APP);
    }

    // --- 30-day counts for the admin -----------------------------------------------

    public function test_stats_fold_rows_into_the_admin_counts(): void
    {
        $stats = View::stats([
            ['status' => 'approved', 'reason' => null, 'total' => '5', 'pauses' => '0', 'stale' => '0'],
            ['status' => 'denied', 'reason' => 'not_me', 'total' => 2, 'pauses' => 1, 'stale' => 0],
            ['status' => 'denied', 'reason' => 'wrong_number', 'total' => 3, 'pauses' => 0, 'stale' => 0],
            ['status' => 'expired', 'reason' => null, 'total' => 4, 'pauses' => 0, 'stale' => 0],
            ['status' => 'pending', 'reason' => null, 'total' => 3, 'pauses' => 0, 'stale' => 2],
            ['status' => 'cancelled', 'reason' => null, 'total' => 1, 'pauses' => 0, 'stale' => 0],
        ]);

        $this->assertSame([
            'total' => 18,
            'approved' => 5,
            'denied' => 5,
            'denied_not_me' => 2,
            'denied_wrong_number' => 3,
            'expired' => 6,
            'cancelled' => 1,
            'pending' => 1,
            'paused' => 1,
        ], $stats);
    }

    public function test_stats_of_nothing_are_zero(): void
    {
        $this->assertSame(0, View::stats([])['total']);
        $this->assertSame(0, View::stats([])['paused']);
    }

    // --- prune: rows older than 30 days ---------------------------------------------

    public function test_retention_equals_the_stats_window(): void
    {
        $this->assertSame(30, Rules::RETENTION_DAYS);
    }

    public function test_prune_deletes_in_batches_and_logs_one_summary(): void
    {
        $log = new LoginApprovalMemoryLogger;
        $batches = [['a', 'b'], ['c']];
        // A real closure with a reference: an arrow fn captures $batches by
        // value, so array_shift would hand out the first batch forever.
        $next = function (int $limit) use (&$batches): array {
            return array_shift($batches) ?? [];
        };
        $removed = LoginApprovalCleanup::prune($log, 2, 4, $next, fn (array $ids) => count($ids));

        $this->assertSame(3, $removed);
        $this->assertSame(['login_approval.cleanup.started', 'login_approval.cleanup.completed'], array_column($log->lines, 'message'));
        $this->assertSame(4, $log->lines[1]['context']['expired']);
        $this->assertSame(3, $log->lines[1]['context']['removed']);
    }

    /** A query that never moves on (or deletes nothing) must not spin the daily job forever. */
    public function test_prune_stops_when_a_batch_makes_no_progress(): void
    {
        $log = new LoginApprovalMemoryLogger;
        $removed = LoginApprovalCleanup::prune($log, 2, 0, fn (int $limit) => ['a', 'b'], fn (array $ids) => 0);

        $this->assertSame(0, $removed);
        $this->assertContains('login_approval.cleanup.stalled', array_column($log->lines, 'message'));
    }

    public function test_prune_stops_when_the_same_batch_comes_back(): void
    {
        $log = new LoginApprovalMemoryLogger;
        $removed = LoginApprovalCleanup::prune($log, 2, 0, fn (int $limit) => ['a', 'b'], fn (array $ids) => count($ids));

        $this->assertSame(2, $removed);
        $this->assertContains('login_approval.cleanup.stalled', array_column($log->lines, 'message'));
    }

    public function test_prune_failure_is_logged_once_and_rethrown(): void
    {
        $log = new LoginApprovalMemoryLogger;
        try {
            LoginApprovalCleanup::prune($log, 10, 0, fn () => throw new \RuntimeException('db'), fn () => 0);
            $this->fail('expected exception');
        } catch (\RuntimeException) {
        }
        $this->assertSame(['login_approval.cleanup.started', 'login_approval.cleanup.failed'], array_column($log->lines, 'message'));
    }

    // --- wiring that cannot be tested without the framework --------------------------

    public function test_keycloak_routes_need_the_login_approval_scope(): void
    {
        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertMatchesRegularExpression("#/login-approval'\\)\\s*->middleware\\(\\['api', 'api\\.auth', 'scope:asn-portal\\.login-approval'#", $provider);
        $this->assertStringContainsString("'asn-portal.login-approval',", $provider, 'scope registered');

        $routes = (string) file_get_contents(__DIR__.'/../routes/login-approval.php');
        $this->assertStringContainsString("Route::post('/challenges'", $routes);
        $this->assertStringContainsString("Route::get('/challenges/{id}'", $routes);
        $this->assertStringContainsString("Route::delete('/challenges/{id}'", $routes);
    }

    public function test_app_routes_are_in_the_kisara_app_group(): void
    {
        $routes = (string) file_get_contents(__DIR__.'/../routes/kisara-app.php');
        $this->assertStringContainsString("Route::get('/login-approvals/pending'", $routes);
        $this->assertStringContainsString("Route::post('/login-approvals/{id}'", $routes);
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString('LoginApprovalCleanup::class)->run()', $provider);
    }
}

class LoginApprovalMemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}
