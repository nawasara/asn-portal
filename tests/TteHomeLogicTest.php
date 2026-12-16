<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\AttentionBuilder;
use Nawasara\AsnPortal\Support\Tte\TteHomeState;
use PHPUnit\Framework\TestCase;

/**
 * The TTE warning on the app home (FR-37): the `tte` block of GET /home and
 * its "Perlu perhatian" item, built from the last status check and the
 * certificate end date recorded from the ASN's own document (FR-36).
 *
 * D-25: the certificate date is used only while
 * kisara_app.tte.record_own_certificate is on (off by default); most tests
 * here cover the "on" case, the last ones the default.
 */
class TteHomeLogicTest extends TestCase
{
    private const GOOD = ['passkeys' => 1, 'authenticators' => 1];

    private static function now(): \DateTimeImmutable
    {
        // 16 Dec 2026 12:00 WIB.
        return new \DateTimeImmutable('2026-12-16T05:00:00+00:00');
    }

    private static function state(array $overrides = []): array
    {
        return $overrides + [
            'status' => 'ISSUE',
            'status_matched_by' => 'email',
            'status_checked_at' => '2026-12-16T01:00:00+00:00',
            'cert_not_after' => '2027-08-27T08:09:12+00:00',
            'cert_recorded_at' => '2026-12-10T03:00:00+00:00',
        ];
    }

    public function test_nothing_known_gives_no_block(): void
    {
        $this->assertNull(TteHomeState::block(null, null, self::now(), true));
        $this->assertNull(TteHomeState::block(self::state(['status' => null, 'status_checked_at' => null, 'cert_not_after' => null, 'cert_recorded_at' => null]), null, self::now(), true));
    }

    public function test_active_account_far_from_expiry_has_no_warning(): void
    {
        $this->assertSame([
            'status' => 'ISSUE',
            'status_checked_at' => '2026-12-16T01:00:00+00:00',
            'cert_not_after' => '2027-08-27',
            'cert_recorded_at' => '2026-12-10T03:00:00+00:00',
            'days_left' => 254,
            'reminder' => false,
            'warn' => null,
            'warn_key' => null,
            'refresh_due' => false,
        ], TteHomeState::block(self::state(), null, self::now(), true));
    }

    public function test_bad_statuses_warn_in_priority_order(): void
    {
        $warn = fn (string $status) => TteHomeState::block(self::state(['status' => $status]), null, self::now(), true)['warn'];

        $this->assertSame('revoked', $warn('REVOKE'));
        $this->assertSame('suspended', $warn('SUSPEND'));
        $this->assertSame('expired', $warn('EXPIRED'));
        $this->assertNull($warn('RENEW'));
        $this->assertNull($warn('NOT_REGISTERED'));
    }

    public function test_expiring_within_thirty_days_warns_with_days_left(): void
    {
        // 30 days left in WIB calendar days: 15 Jan 2027 (WIB).
        $block = TteHomeState::block(self::state(['cert_not_after' => '2027-01-15T03:00:00+00:00']), null, self::now(), true);
        $this->assertSame('expiring_soon', $block['warn']);
        $this->assertSame(30, $block['days_left']);
        $this->assertSame('expiring_soon:2027-01-15:ISSUE', $block['warn_key']);

        $later = TteHomeState::block(self::state(['cert_not_after' => '2027-01-16T03:00:00+00:00']), null, self::now(), true);
        $this->assertNull($later['warn']);

        $today = TteHomeState::block(self::state(['cert_not_after' => '2026-12-16T16:00:00+00:00']), null, self::now(), true);
        $this->assertSame(0, $today['days_left'], '23:00 WIB the same day');
        $this->assertSame('expiring_soon', $today['warn']);
    }

    public function test_recorded_certificate_in_the_past_warns_expired_unless_a_later_check_says_active(): void
    {
        $ended = '2026-10-15T03:39:04+00:00';

        $this->assertSame('expired', TteHomeState::block(self::state(['cert_not_after' => $ended, 'status' => null, 'status_checked_at' => null]), null, self::now(), true)['warn']);
        $this->assertSame('expired', TteHomeState::block(self::state(['cert_not_after' => $ended, 'status_checked_at' => '2026-10-01T00:00:00+00:00']), null, self::now(), true)['warn']);
        // Checked ISSUE after that date: renewed, the recorded date is just old.
        $this->assertNull(TteHomeState::block(self::state(['cert_not_after' => $ended]), null, self::now(), true)['warn']);
    }

    public function test_refresh_is_due_once_a_day_and_only_after_a_first_check(): void
    {
        $this->assertFalse(TteHomeState::block(self::state(['status_checked_at' => '2026-12-15T06:00:00+00:00']), null, self::now(), true)['refresh_due']);
        $this->assertTrue(TteHomeState::block(self::state(['status_checked_at' => '2026-12-15T05:00:00+00:00']), null, self::now(), true)['refresh_due']);
        $this->assertFalse(TteHomeState::block(self::state(['status' => null, 'status_checked_at' => null]), null, self::now(), true)['refresh_due']);
    }

    public function test_attention_item_texts(): void
    {
        $item = fn (array $s) => TteHomeState::attentionItem(TteHomeState::block(self::state($s), null, self::now(), true));

        $this->assertSame([
            'kind' => 'tte_warning',
            'title' => 'TTE Anda berakhir 12 hari lagi',
            'body' => 'Perbarui sertifikat sebelum 28 Des.',
            'action' => ['route' => '/services-launcher/tte', 'label' => 'Cek TTE'],
        ], $item(['cert_not_after' => '2026-12-28T03:00:00+00:00']));
        $this->assertSame('TTE Anda berakhir hari ini', $item(['cert_not_after' => '2026-12-16T10:00:00+00:00'])['title']);
        $this->assertSame('Sertifikat TTE sudah berakhir', $item(['status' => 'EXPIRED'])['title']);
        $this->assertSame('Akun TTE ditangguhkan', $item(['status' => 'SUSPEND'])['title']);
        $this->assertSame('Sertifikat TTE dicabut', $item(['status' => 'REVOKE'])['title']);
        $this->assertNull($item([]));
        $this->assertNull(TteHomeState::attentionItem(null));
    }

    public function test_home_attention_lists_the_tte_item_after_vpn(): void
    {
        $tte = TteHomeState::block(self::state(['status' => 'SUSPEND']), null, self::now(), true);
        $items = AttentionBuilder::compose(self::GOOD, [['days_left' => 5, 'expires_at' => null]], 2, null, $tte);

        $this->assertSame(['vpn_expiring', 'tte_warning', 'security_notice_unacknowledged'], array_column($items, 'kind'));
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, [], 0, 0, TteHomeState::block(self::state(), null, self::now(), true)));
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, [], 0, 0));
    }

    public function test_with_certificate_dates_off_only_the_status_warns(): void
    {
        $block = TteHomeState::block(self::state(['cert_not_after' => '2026-12-28T03:00:00+00:00']), null, self::now(), false);

        $this->assertSame([
            'status' => 'ISSUE',
            'status_checked_at' => '2026-12-16T01:00:00+00:00',
            'cert_not_after' => null,
            'cert_recorded_at' => null,
            'days_left' => null,
            'reminder' => false,
            'warn' => null,
            'warn_key' => null,
            'refresh_due' => false,
        ], $block, 'an end date 12 days away is not shown and does not warn');

        $this->assertNull(TteHomeState::block(self::state(['cert_not_after' => '2026-10-15T03:39:04+00:00', 'status_checked_at' => '2026-10-01T00:00:00+00:00']), null, self::now(), false)['warn'], 'a past recorded date is ignored');
        $this->assertSame('suspended', TteHomeState::block(self::state(['status' => 'SUSPEND']), null, self::now(), false)['warn']);
        $this->assertSame('expired::EXPIRED', TteHomeState::block(self::state(['status' => 'EXPIRED']), null, self::now(), false)['warn_key']);
    }

    public function test_with_certificate_dates_off_a_recorded_date_alone_gives_no_block(): void
    {
        $this->assertNull(TteHomeState::block(self::state(['status' => null, 'status_checked_at' => null]), null, self::now(), false));
    }

    private static function reminder(string $date): array
    {
        return ['cert_not_after' => $date, 'checked_at' => '2026-12-14T02:00:00+00:00', 'nik_last4' => '0001'];
    }

    public function test_reminder_date_is_used_even_with_own_document_recording_off(): void
    {
        $block = TteHomeState::block(self::state(), self::reminder('2026-12-28'), self::now(), false);

        $this->assertSame('2026-12-28', $block['cert_not_after']);
        $this->assertSame('2026-12-14T02:00:00+00:00', $block['cert_recorded_at'], 'when BSrE was last asked');
        $this->assertSame(12, $block['days_left']);
        $this->assertTrue($block['reminder']);
        $this->assertSame('expiring_soon', $block['warn']);
        $this->assertSame('TTE Anda berakhir 12 hari lagi', TteHomeState::attentionItem($block)['title']);
    }

    public function test_reminder_alone_gives_a_block_and_a_passed_date_warns_expired(): void
    {
        $noStatus = self::state(['status' => null, 'status_checked_at' => null]);

        $this->assertSame('2028-12-13', TteHomeState::block(null, self::reminder('2028-12-13'), self::now(), false)['cert_not_after']);
        $this->assertNull(TteHomeState::block(null, self::reminder('2028-12-13'), self::now(), false)['warn']);
        $this->assertSame('expired', TteHomeState::block($noStatus, self::reminder('2026-12-15'), self::now(), false)['warn']);
        $this->assertSame('expiring_soon', TteHomeState::block($noStatus, self::reminder('2026-12-16'), self::now(), false)['warn'], 'ends today');
    }

    public function test_reminder_wins_over_an_own_document_date(): void
    {
        $block = TteHomeState::block(self::state(['cert_not_after' => '2026-12-20T00:00:00+00:00']), self::reminder('2028-12-13'), self::now(), true);

        $this->assertSame('2028-12-13', $block['cert_not_after']);
        $this->assertNull($block['warn']);
    }
}
