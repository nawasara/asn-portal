<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\AttentionBuilder;
use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;
use Nawasara\AsnPortal\Services\KisaraApp\PicAlertListener;
use Nawasara\AsnPortal\Services\KisaraApp\VpnExpiryNotifier;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules of the VPN expiry notices and the PIC alert notices (FR-15):
 * threshold selection, marker keys, flap key and window, open-alert count.
 */
class KisaraAppVpnPicLogicTest extends TestCase
{
    private function at(string $iso): \DateTimeImmutable
    {
        return new \DateTimeImmutable($iso);
    }

    public function test_only_14_and_3_days_left_are_due(): void
    {
        $this->assertSame(14, VpnExpiryNotifier::dueThreshold(14));
        $this->assertSame(3, VpnExpiryNotifier::dueThreshold(3));

        foreach ([null, -1, 0, 1, 2, 4, 13, 15, 30] as $days) {
            $this->assertNull(VpnExpiryNotifier::dueThreshold($days), (string) $days);
        }
    }

    public function test_days_left_counts_calendar_days_in_wib(): void
    {
        $now = $this->at('2026-12-05T07:00:00+07:00');

        // Ends early in the morning of D+14: still 14 for a 07:00 run.
        $this->assertSame(14, VpnExpiryNotifier::calendarDaysLeft($this->at('2026-12-19T05:00:00+07:00'), $now));
        $this->assertSame(14, VpnExpiryNotifier::calendarDaysLeft($this->at('2026-12-19T23:30:00+07:00'), $now));
        $this->assertSame(3, VpnExpiryNotifier::calendarDaysLeft($this->at('2026-12-08T10:00:00+07:00'), $now));
        $this->assertSame(0, VpnExpiryNotifier::calendarDaysLeft($this->at('2026-12-05T23:00:00+07:00'), $now));
        $this->assertSame(-1, VpnExpiryNotifier::calendarDaysLeft($this->at('2026-12-04T10:00:00+07:00'), $now));
    }

    public function test_days_left_reads_utc_timestamps_as_wib_dates(): void
    {
        // 2026-12-18 20:00 UTC is 19 Dec 03:00 WIB.
        $now = $this->at('2026-12-05T00:00:00+00:00');
        $this->assertSame('2026-12-19', VpnExpiryNotifier::expiryDate($this->at('2026-12-18T20:00:00+00:00')));
        $this->assertSame(14, VpnExpiryNotifier::calendarDaysLeft($this->at('2026-12-18T20:00:00+00:00'), $now));
    }

    public function test_marker_key_is_per_vpn_threshold_and_expiry_date(): void
    {
        $a = VpnExpiryNotifier::markerKey(7, 14, '2026-12-19');

        $this->assertSame($a, VpnExpiryNotifier::markerKey(7, 14, '2026-12-19'));
        $this->assertNotSame($a, VpnExpiryNotifier::markerKey(7, 3, '2026-12-19'));
        $this->assertNotSame($a, VpnExpiryNotifier::markerKey(8, 14, '2026-12-19'));
        // A renewed account (new end date) is warned again.
        $this->assertNotSame($a, VpnExpiryNotifier::markerKey(7, 14, '2027-01-19'));
    }

    public function test_marker_outlives_the_largest_threshold(): void
    {
        $this->assertGreaterThan(max(VpnExpiryNotifier::THRESHOLDS), VpnExpiryNotifier::MARKER_TTL_DAYS);
    }

    public function test_vpn_notice_text_and_topic(): void
    {
        $this->assertSame('VPN vpn-budi berakhir 14 hari lagi', VpnExpiryNotifier::body('vpn-budi', 14));
        $this->assertSame('VPN vpn-budi berakhir 3 hari lagi', VpnExpiryNotifier::body('vpn-budi', 3));
        $this->assertSame('services', NotificationTopics::channelFor(VpnExpiryNotifier::TOPIC));
    }

    public function test_pic_alert_titles_and_topic(): void
    {
        $this->assertSame('Layanan bermasalah', PicAlertListener::title(PicAlertListener::KIND_DOWN));
        $this->assertSame('Layanan pulih', PicAlertListener::title(PicAlertListener::KIND_UP));
        $this->assertSame('services', NotificationTopics::channelFor(PicAlertListener::TOPIC));
    }

    public function test_only_the_uptime_down_rule_on_monitors_is_a_site_alert(): void
    {
        $this->assertTrue(PicAlertListener::isSiteDownRule('uptime.monitor.down', 'UptimeMonitor'));
        $this->assertFalse(PicAlertListener::isSiteDownRule('uptime.monitor.down', 'Other'));
        $this->assertFalse(PicAlertListener::isSiteDownRule('sync.job.failed.uptime', 'UptimeMonitor'));
    }

    public function test_flap_key_is_per_direction_and_monitor_with_a_ten_minute_window(): void
    {
        $this->assertSame(600, PicAlertListener::FLAP_WINDOW_SECONDS);

        $down = PicAlertListener::flapKey(PicAlertListener::KIND_DOWN, '12');

        $this->assertSame($down, PicAlertListener::flapKey(PicAlertListener::KIND_DOWN, '12'));
        $this->assertNotSame($down, PicAlertListener::flapKey(PicAlertListener::KIND_UP, '12'));
        $this->assertNotSame($down, PicAlertListener::flapKey(PicAlertListener::KIND_DOWN, '13'));
    }

    public function test_open_count_is_distinct_firing_hosts_the_caller_holds(): void
    {
        $own = ['a.ponorogo.go.id', 'b.ponorogo.go.id'];

        $this->assertSame(0, PicAlertListener::countOpen([], $own));
        $this->assertSame(0, PicAlertListener::countOpen(['x.ponorogo.go.id'], $own));
        $this->assertSame(1, PicAlertListener::countOpen(['a.ponorogo.go.id', 'a.ponorogo.go.id', 'x.ponorogo.go.id'], $own));
        $this->assertSame(2, PicAlertListener::countOpen(['a.ponorogo.go.id', 'b.ponorogo.go.id'], $own));
        $this->assertSame(0, PicAlertListener::countOpen(['a.ponorogo.go.id'], []));
    }

    public function test_open_count_feeds_the_home_attention_item(): void
    {
        $items = AttentionBuilder::compose(['passkeys' => 1, 'authenticators' => 1], [], 0, 2);

        $this->assertSame([AttentionBuilder::KIND_PIC_ALERT_OPEN], array_column($items, 'kind'));
        $this->assertSame([], AttentionBuilder::compose(['passkeys' => 1, 'authenticators' => 1], [], 0, 0));
    }
}
