<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\KisaraAppDevice;
use PHPUnit\Framework\TestCase;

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
}
