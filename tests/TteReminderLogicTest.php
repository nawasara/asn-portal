<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Support\Tte\TteProfile;
use Nawasara\AsnPortal\Support\Tte\TteReminderSchedule;
use PHPUnit\Framework\TestCase;

/**
 * Pengingat masa berlaku TTE (FR-37b, D-27): reading the BSrE profile of a
 * NIK, accepting it only for the caller's own NIP, and the 30/14/7/1-day
 * reminders.
 */
class TteReminderLogicTest extends TestCase
{
    private const NIK = '3502011234560001';

    private const NIP = '198001012005012001';

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/fixtures/tte/'.$name);
    }

    private function client(Factory $http, TteMemoryLogger $log): EsignClient
    {
        return new EsignClient($http, fn () => ['url' => 'http://esign.test', 'username' => 'kisara', 'password' => 'secret-pass'], $log);
    }

    public function test_profile_keeps_only_the_nip_status_and_latest_end_date(): void
    {
        $profile = TteProfile::parse(json_decode(self::fixture('profile-verified.json'), true));

        $this->assertSame(['nip' => self::NIP, 'status_user' => 'VERIFIED', 'valid_until' => '2028-12-13'], $profile);
    }

    public function test_profile_dates_are_dd_mm_yyyy_and_bad_ones_are_ignored(): void
    {
        $this->assertSame('2028-12-13', TteProfile::date('13-12-2028'));
        $this->assertNull(TteProfile::date('2028-12-13'));
        $this->assertNull(TteProfile::date('31-02-2028'));
        $this->assertNull(TteProfile::date('null'));
        $this->assertNull(TteProfile::date(null));

        $profile = TteProfile::parse(['success' => true, 'data' => ['nip' => self::NIP, 'sertifikat' => [['berlaku_sampai' => 'x'], 'junk']]]);
        $this->assertSame(['nip' => self::NIP, 'status_user' => null, 'valid_until' => null], $profile);
    }

    public function test_profile_without_success_or_data_is_not_a_profile(): void
    {
        $this->assertNull(TteProfile::parse(['success' => false, 'message' => 'Data tidak ditemukan']));
        $this->assertNull(TteProfile::parse(['success' => true, 'data' => null]));
        $this->assertNull(TteProfile::parse(['success' => true, 'data' => ['nama' => 'X']]), 'no NIP, nothing to match');
    }

    public function test_only_the_callers_own_nip_is_accepted(): void
    {
        $profile = ['nip' => self::NIP, 'status_user' => 'VERIFIED', 'valid_until' => '2028-12-13'];

        $this->assertTrue(TteProfile::belongsTo($profile, self::NIP));
        $this->assertFalse(TteProfile::belongsTo($profile, '198001012005012002'));
        $this->assertFalse(TteProfile::belongsTo(['nip' => ' ', 'status_user' => null, 'valid_until' => null], ' '));
        $this->assertFalse(TteProfile::belongsTo(null, self::NIP));
    }

    public function test_client_profile_calls_get_with_the_nik_and_never_logs_it(): void
    {
        $http = new Factory;
        $log = new TteMemoryLogger;
        $http->fake(['http://esign.test/api/user/profile/'.self::NIK => Factory::response(self::fixture('profile-verified.json'), 200)]);

        $result = $this->client($http, $log)->profile(self::NIK);

        $this->assertSame(['outcome' => 'ok', 'profile' => ['nip' => self::NIP, 'status_user' => 'VERIFIED', 'valid_until' => '2028-12-13']], $result);
        $http->assertSent(fn (Request $r) => $r->method() === 'GET' && $r->header('Authorization')[0] === 'Basic '.base64_encode('kisara:secret-pass'));
        $logged = (string) json_encode($log->records);
        foreach ([self::NIK, self::NIP, 'SITI', 'siti.contoh', 'BEGIN CERTIFICATE', 'FEDCBA'] as $needle) {
            $this->assertStringNotContainsString($needle, $logged, "log leaks {$needle}");
        }
    }

    public function test_client_profile_outcomes(): void
    {
        $cases = [
            [Factory::response(self::fixture('profile-email-400.txt'), 400), 'unavailable'],
            [Factory::response('{"success":false,"message":"Data tidak ditemukan"}', 200), 'not_found'],
            [Factory::response('', 503), 'unavailable'],
            [Factory::failedConnection(), 'unavailable'],
        ];
        foreach ($cases as [$response, $expected]) {
            $http = new Factory;
            $http->fake(['*' => $response]);
            $this->assertSame($expected, $this->client($http, new TteMemoryLogger)->profile(self::NIK)['outcome']);
        }
    }

    public function test_client_profile_refuses_anything_but_a_nik_without_a_request(): void
    {
        $http = new Factory;
        $http->fake();

        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'invalid_nik'], $this->client($http, new TteMemoryLogger)->profile('../x'));
        $http->assertNothingSent();
    }

    public function test_reminders_go_out_at_30_14_7_and_1_days(): void
    {
        foreach ([30, 14, 7, 1] as $days) {
            $this->assertSame($days, TteReminderSchedule::dueThreshold($days));
        }
        foreach ([31, 29, 8, 2, 0, -1] as $days) {
            $this->assertNull(TteReminderSchedule::dueThreshold($days));
        }
    }

    public function test_reminder_texts(): void
    {
        $this->assertSame('TTE Anda berakhir 14 hari lagi', TteReminderSchedule::title(14));
        $this->assertSame('TTE Anda berakhir besok', TteReminderSchedule::title(1));
        $this->assertSame('Perpanjang sertifikat sebelum 13 Des 2028.', TteReminderSchedule::body('2028-12-13'));
    }

    public function test_each_threshold_is_claimed_once_per_end_date(): void
    {
        $first = TteReminderSchedule::claim(null, null, '2028-12-13', 30);
        $this->assertSame(['until' => '2028-12-13', 'days' => '30'], $first);

        $this->assertNull(TteReminderSchedule::claim('2028-12-13', '30', '2028-12-13', 30), 'already sent');
        $this->assertSame(['until' => '2028-12-13', 'days' => '30,14'], TteReminderSchedule::claim('2028-12-13', '30', '2028-12-13', 14));

        // Renewed certificate: a new end date starts a fresh list.
        $this->assertSame(['until' => '2030-12-13', 'days' => '30'], TteReminderSchedule::claim('2028-12-13', '30,14,7,1', '2030-12-13', 30));
    }

    public function test_calendar_days_left_in_wib(): void
    {
        // 16 Dec 2026 23:30 WIB.
        $now = new \DateTimeImmutable('2026-12-16T16:30:00+00:00');

        $this->assertSame(1, TteReminderSchedule::daysLeft('2026-12-17', $now));
        $this->assertSame(0, TteReminderSchedule::daysLeft('2026-12-16', $now));
        $this->assertSame(-1, TteReminderSchedule::daysLeft('2026-12-15', $now));
    }

    public function test_nik_is_masked_with_bullets_for_the_app(): void
    {
        $this->assertSame('••••••••••••0001', TteReminderSchedule::maskedNik('0001'));
    }

    public function test_unregistered_nik_is_not_found_and_answered_like_a_nip_mismatch(): void
    {
        $http = new Factory;
        $http->fake(['*' => Factory::response(self::fixture('profile-not-registered.json'), 200, ['Content-Type' => 'application/json'])]);

        $this->assertSame(['outcome' => 'not_found'], $this->client($http, new TteMemoryLogger)->profile(self::NIK));
        $this->assertNull(TteProfile::parse(json_decode(self::fixture('profile-not-registered.json'), true)));

        // Same 422 nik_mismatch as a profile of another person, so whether a
        // NIK has a BSrE account is never revealed.
        $controller = (string) file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/TteController.php');
        $this->assertStringContainsString("if (\$answer['outcome'] !== 'ok' || ! TteProfile::belongsTo(\$answer['profile'], \$nip)) {", $controller);
        $this->assertSame(1, substr_count($controller, "\$this->error(422, 'nik_mismatch'"), 'one answer for both cases');
    }
}
