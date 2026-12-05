<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\KisaraAppSettingsRules as Rules;
use Nawasara\AsnPortal\Support\KisaraAppUsagePresenter;
use PHPUnit\Framework\TestCase;

/**
 * Admin page "Aplikasi Kisara" (FR-20, FR-21): validation, settings
 * resolution order (database, then env) and the usage presenter.
 */
class KisaraAppUsageLogicTest extends TestCase
{
    private function valid(array $override = []): array
    {
        return $override + [
            Rules::MIN_VERSION => '10',
            Rules::RECOMMENDED_VERSION => '12',
            Rules::SUPPORT_URL => 'https://support.example.test/help',
        ];
    }

    public function test_valid_input_with_reason_passes(): void
    {
        $this->assertSame([], Rules::validate($this->valid(), 'Rilis 1.2 memperbaiki login'));
    }

    public function test_version_codes_must_be_non_negative_integers(): void
    {
        foreach (['-1', '1.5', 'abc', '', ' ', '99999999999', '1e3'] as $bad) {
            $errors = Rules::validate($this->valid([Rules::MIN_VERSION => $bad]), 'alasan');
            $this->assertArrayHasKey(Rules::MIN_VERSION, $errors, "min {$bad}");
        }
        $this->assertSame([], Rules::validate($this->valid([Rules::MIN_VERSION => '0', Rules::RECOMMENDED_VERSION => '0']), 'alasan'));
    }

    public function test_recommended_must_not_be_lower_than_minimum(): void
    {
        $errors = Rules::validate($this->valid([Rules::MIN_VERSION => '20', Rules::RECOMMENDED_VERSION => '19']), 'alasan');
        $this->assertArrayHasKey(Rules::RECOMMENDED_VERSION, $errors);
        $this->assertSame([], Rules::validate($this->valid([Rules::MIN_VERSION => '20', Rules::RECOMMENDED_VERSION => '20']), 'alasan'));
    }

    public function test_recommended_zero_means_no_card_even_above_zero_minimum(): void
    {
        $this->assertSame([], Rules::validate($this->valid([Rules::MIN_VERSION => '20', Rules::RECOMMENDED_VERSION => '0']), 'alasan'));
    }

    public function test_support_url_must_be_https(): void
    {
        foreach (['http://x.test', 'ftp://x.test', 'javascript:alert(1)', '//x.test', 'https://', 'https://u:p@x.test', 'https://x.test/a b', ' https://x.test', ''] as $bad) {
            $this->assertArrayHasKey(Rules::SUPPORT_URL, Rules::validate($this->valid([Rules::SUPPORT_URL => $bad]), 'alasan'), $bad);
        }
    }

    public function test_reason_is_required_and_at_most_200_characters(): void
    {
        $this->assertArrayHasKey('reason', Rules::validate($this->valid(), null));
        $this->assertArrayHasKey('reason', Rules::validate($this->valid(), '   '));
        $this->assertSame([], Rules::validate($this->valid(), str_repeat('a', 200)));
        $this->assertArrayHasKey('reason', Rules::validate($this->valid(), str_repeat('a', 201)));
    }

    public function test_raising_the_minimum_is_detected(): void
    {
        $this->assertTrue(Rules::raisesMinimum(10, 11));
        $this->assertFalse(Rules::raisesMinimum(10, 10));
        $this->assertFalse(Rules::raisesMinimum(10, 0));
    }

    public function test_database_value_wins_over_config(): void
    {
        $out = Rules::resolve(
            [Rules::MIN_VERSION => '30', Rules::RECOMMENDED_VERSION => '0', Rules::SUPPORT_URL => 'https://db.example.test'],
            [Rules::MIN_VERSION => 5, Rules::RECOMMENDED_VERSION => 8, Rules::SUPPORT_URL => 'https://env.example.test'],
        );

        $this->assertSame(['value' => 30, 'source' => 'database'], $out[Rules::MIN_VERSION]);
        $this->assertSame(['value' => 0, 'source' => 'database'], $out[Rules::RECOMMENDED_VERSION], 'a stored 0 is a real value, not "missing"');
        $this->assertSame(['value' => 'https://db.example.test', 'source' => 'database'], $out[Rules::SUPPORT_URL]);
    }

    public function test_missing_or_invalid_row_falls_back_to_config(): void
    {
        $out = Rules::resolve(
            [Rules::MIN_VERSION => 'garbage', Rules::SUPPORT_URL => 'http://insecure.example.test'],
            [Rules::MIN_VERSION => '5', Rules::RECOMMENDED_VERSION => 8, Rules::SUPPORT_URL => 'https://env.example.test'],
        );

        $this->assertSame(['value' => 5, 'source' => 'config'], $out[Rules::MIN_VERSION]);
        $this->assertSame(['value' => 8, 'source' => 'config'], $out[Rules::RECOMMENDED_VERSION]);
        $this->assertSame(['value' => 'https://env.example.test', 'source' => 'config'], $out[Rules::SUPPORT_URL]);
    }

    public function test_empty_everything_resolves_to_safe_defaults(): void
    {
        $out = Rules::resolve([], []);

        $this->assertSame(0, $out[Rules::MIN_VERSION]['value']);
        $this->assertSame(0, $out[Rules::RECOMMENDED_VERSION]['value']);
        $this->assertSame('', $out[Rules::SUPPORT_URL]['value']);
    }

    public function test_presenter_splits_devices_and_computes_unread_share(): void
    {
        $out = KisaraAppUsagePresenter::present(
            ['total' => '10', 'active' => '7'],
            '4',
            [
                ['type' => 'announcement', 'total' => '6', 'unread' => '3'],
                ['type' => 'security.new_login', 'total' => '14', 'unread' => '1'],
            ],
        );

        $this->assertSame(['active' => 7, 'revoked' => 3, 'total' => 10], $out['devices']);
        $this->assertSame(4, $out['active_asn']);
        $this->assertSame(20, $out['notifications']['total']);
        $this->assertSame(4, $out['notifications']['unread']);
        $this->assertSame(20, $out['notifications']['unread_share']);
        $this->assertSame(['security.new_login', 'announcement'], array_column($out['notifications']['by_type'], 'type'), 'largest type first');
        $this->assertSame('Masuk dari perangkat baru', $out['notifications']['by_type'][0]['label']);
    }

    public function test_presenter_handles_empty_tables_and_null_sums(): void
    {
        $out = KisaraAppUsagePresenter::present(['total' => 0, 'active' => null], null, []);

        $this->assertSame(['active' => 0, 'revoked' => 0, 'total' => 0], $out['devices']);
        $this->assertSame(0, $out['active_asn']);
        $this->assertNull($out['notifications']['unread_share']);
        $this->assertSame([], $out['notifications']['by_type']);
    }

    public function test_presenter_never_exposes_per_asn_data_and_keeps_unknown_types(): void
    {
        $out = KisaraAppUsagePresenter::present(['total' => 1, 'active' => 1], 1, [['type' => 'new.kind', 'total' => 2, 'unread' => 5, 'sub' => 'x']]);

        $this->assertSame('new.kind', $out['notifications']['by_type'][0]['label']);
        $this->assertSame(2, $out['notifications']['by_type'][0]['unread'], 'unread is capped at total');
        $this->assertSame(['type', 'label', 'total', 'unread'], array_keys($out['notifications']['by_type'][0]));
        $this->assertStringNotContainsString('"sub"', json_encode($out));
    }
}
