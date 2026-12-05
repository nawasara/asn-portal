<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\DeviceCleanup;
use Nawasara\AsnPortal\Support\KisaraAppDevice;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Pure rules behind POST/DELETE /kisara-app/devices.
 */
class KisaraAppDeviceLogicTest extends TestCase
{
    private function token(int $length = 163): string
    {
        return substr(str_repeat('AbC123_-:xYz', 30), 0, $length);
    }

    public function test_fcm_shaped_token_is_valid(): void
    {
        $this->assertTrue(KisaraAppDevice::isValidToken($this->token()));
        $this->assertTrue(KisaraAppDevice::isValidToken($this->token(32)));
        $this->assertTrue(KisaraAppDevice::isValidToken($this->token(255)));
    }

    public function test_empty_short_long_or_oddly_shaped_token_is_invalid(): void
    {
        foreach ([null, '', 'short', $this->token(31), $this->token(256), $this->token(40).' x', $this->token(40)."\n", $this->token(40).'/', $this->token(40).'é', 12345, []] as $bad) {
            $this->assertFalse(KisaraAppDevice::isValidToken($bad), var_export($bad, true));
        }
    }

    public function test_token_pattern_matches_the_validity_check(): void
    {
        $this->assertSame(1, preg_match(KisaraAppDevice::TOKEN_PATTERN, $this->token()));
        $this->assertSame(0, preg_match(KisaraAppDevice::TOKEN_PATTERN, $this->token().'!'));
    }

    public function test_label_loses_control_characters_and_surrounding_space(): void
    {
        $this->assertSame('Pixel 8', KisaraAppDevice::cleanLabel("  Pixel\x00 8\x1F\x7F\n "));
        $this->assertSame('Redmi Note', KisaraAppDevice::cleanLabel("Redmi\tNote"));
    }

    public function test_blank_or_non_string_label_becomes_null(): void
    {
        foreach ([null, '', "  \n\t ", "\x00\x01", 5, []] as $blank) {
            $this->assertNull(KisaraAppDevice::cleanLabel($blank));
        }
    }

    public function test_label_keeps_unicode_and_is_not_truncated_here(): void
    {
        $long = str_repeat('é', 61);
        $this->assertSame('HP Dinas é', KisaraAppDevice::cleanLabel('HP Dinas é'));
        $this->assertSame($long, KisaraAppDevice::cleanLabel($long));
        $this->assertGreaterThan(KisaraAppDevice::LABEL_MAX, mb_strlen($long));
    }

    public function test_outcome_is_created_when_token_is_new(): void
    {
        $this->assertSame(KisaraAppDevice::CREATED, KisaraAppDevice::outcome(null, 'sub-a'));
    }

    public function test_outcome_is_refreshed_for_the_same_sub(): void
    {
        $this->assertSame(KisaraAppDevice::REFRESHED, KisaraAppDevice::outcome('sub-a', 'sub-a'));
    }

    public function test_outcome_is_moved_when_another_sub_held_the_token(): void
    {
        $this->assertSame(KisaraAppDevice::MOVED, KisaraAppDevice::outcome('sub-a', 'sub-b'));
    }

    public function test_token_is_masked_to_its_last_eight_characters(): void
    {
        $this->assertSame('ABCDEFGH', KisaraAppDevice::mask('xxxxxxxxxxxxxxxxxxABCDEFGH'));
        $this->assertSame('abc', KisaraAppDevice::mask('abc'));
        $this->assertSame('', KisaraAppDevice::mask(null));
    }

    public function test_platform_is_limited_to_the_known_list(): void
    {
        $this->assertSame(['android', 'ios'], KisaraAppDevice::PLATFORMS);
    }

    public function test_session_id_of_keycloak_shape_is_kept(): void
    {
        $this->assertSame('3f2a9c1e-7b4d-4e0a-9c1e-0a1b2c3d4e5f', KisaraAppDevice::cleanSessionId('3f2a9c1e-7b4d-4e0a-9c1e-0a1b2c3d4e5f'));
        $this->assertSame('a.b_c-D9', KisaraAppDevice::cleanSessionId('a.b_c-D9'));
        $this->assertSame(str_repeat('a', 64), KisaraAppDevice::cleanSessionId(str_repeat('a', 64)));
    }

    public function test_missing_or_malformed_session_id_becomes_null(): void
    {
        foreach ([null, '', str_repeat('a', 65), 'has space', "abc
", 'a/b', 'é', 123, [], true] as $bad) {
            $this->assertNull(KisaraAppDevice::cleanSessionId($bad), var_export($bad, true));
        }
    }

    public function test_same_session_cannot_revive_a_revoked_device(): void
    {
        $this->assertSame(KisaraAppDevice::REVOKED, KisaraAppDevice::outcome('sub-a', 'sub-a', true, 'sid-1', 'sid-1'));
    }

    public function test_token_without_a_session_id_cannot_revive_a_revoked_device(): void
    {
        $this->assertSame(KisaraAppDevice::REVOKED, KisaraAppDevice::outcome('sub-a', 'sub-a', true, 'sid-1', null));
        $this->assertSame(KisaraAppDevice::REVOKED, KisaraAppDevice::outcome('sub-a', 'sub-a', true, null, null));
    }

    public function test_fresh_sign_in_revives_a_revoked_device(): void
    {
        $this->assertSame(KisaraAppDevice::REFRESHED, KisaraAppDevice::outcome('sub-a', 'sub-a', true, 'sid-1', 'sid-2'));
        $this->assertSame(KisaraAppDevice::REFRESHED, KisaraAppDevice::outcome('sub-a', 'sub-a', true, null, 'sid-2'));
        $this->assertSame(KisaraAppDevice::REFRESHED, KisaraAppDevice::outcome('sub-a', 'sub-a', false, 'sid-1', 'sid-1'));
    }

    public function test_token_held_by_another_sub_moves_to_the_caller_even_if_revoked(): void
    {
        $this->assertSame(KisaraAppDevice::MOVED, KisaraAppDevice::outcome('sub-a', 'sub-b', true, 'sid-1', 'sid-9'));
        $this->assertSame(KisaraAppDevice::MOVED, KisaraAppDevice::outcome('sub-a', 'sub-b', false, 'sid-1', 'sid-9'));
    }

    public function test_register_keeps_one_row_per_token_and_does_not_clear_a_same_session_revoke(): void
    {
        $model = file_get_contents(__DIR__.'/../src/Models/KisaraApp/Device.php');
        $this->assertStringContainsString('KisaraAppDevice::REVOKED', $model);
        $this->assertStringContainsString("where('fcm_token', \$token)->lockForUpdate()", $model);

        $controller = file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/DeviceController.php');
        $this->assertStringContainsString('KisaraAppDevice::REVOKED', $controller);
        $this->assertStringContainsString('Log::warning(', $controller, 'a moved token is a warning, not info');
    }

    public function test_devices_are_stale_after_35_days_longer_than_the_30_day_offline_idle(): void
    {
        $this->assertSame(35, KisaraAppDevice::STALE_AFTER_DAYS);
        $this->assertGreaterThan(30, KisaraAppDevice::STALE_AFTER_DAYS);
        $this->assertSame(35, KisaraAppDevice::staleDays(null));
        $this->assertSame(35, KisaraAppDevice::staleDays(0));
        $this->assertSame(35, KisaraAppDevice::staleDays('x'));
        $this->assertSame(60, KisaraAppDevice::staleDays(60));
        $this->assertSame(31, KisaraAppDevice::staleDays(5), 'never below the offline idle limit');
    }

    public function test_stale_prune_deletes_in_batches_and_logs_one_summary(): void
    {
        $batches = [[1, 2], [3]];
        $deleted = [];
        $log = new DeviceMemoryLogger();

        $n = DeviceCleanup::prune($log, 35, 2, function (int $limit) use (&$batches) {
            return array_shift($batches) ?? [];
        }, function (array $ids) use (&$deleted) {
            $deleted = array_merge($deleted, $ids);

            return count($ids);
        });

        $this->assertSame(3, $n);
        $this->assertSame([1, 2, 3], $deleted);
        $this->assertSame(['kisara_app.devices.cleanup.started', 'kisara_app.devices.cleanup.completed'], array_column($log->lines, 'message'));
        $done = $log->lines[1]['context'];
        $this->assertSame(3, $done['removed']);
        $this->assertSame(35, $done['stale_days']);
        $this->assertArrayHasKey('duration_ms', $done);
    }

    public function test_stale_prune_with_nothing_stale_still_logs_the_summary(): void
    {
        $log = new DeviceMemoryLogger();

        $n = DeviceCleanup::prune($log, 35, 1000, fn () => [], fn () => $this->fail('nothing to delete'));

        $this->assertSame(0, $n);
        $this->assertSame(0, $log->lines[1]['context']['removed']);
    }

    public function test_stale_prune_failure_is_logged_once_and_rethrown(): void
    {
        $log = new DeviceMemoryLogger();

        try {
            DeviceCleanup::prune($log, 35, 1000, fn () => throw new \RuntimeException('db down'), fn () => 0);
            $this->fail('expected the error to escape');
        } catch (\RuntimeException) {
        }

        $this->assertSame(['kisara_app.devices.cleanup.started', 'kisara_app.devices.cleanup.failed'], array_column($log->lines, 'message'));
        $this->assertSame('error', $log->lines[1]['level']);
    }

    public function test_stale_prune_is_scheduled_daily(): void
    {
        $provider = file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertMatchesRegularExpression('#DeviceCleanup::class\)->run\(\)\)\s*->name\(\'nawasara-asn-portal:prune-kisara-app-devices\'\)\s*->dailyAt\(#', $provider);
    }
}

class DeviceMemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}
