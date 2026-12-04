<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\ModuleAccess;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules behind /me `modules` and the version codes (FR-18, FR-20).
 */
class KisaraAppModuleLogicTest extends TestCase
{
    public function test_module_key_strips_the_prefix_and_ignores_other_apps(): void
    {
        $this->assertSame('attendance', ModuleAccess::moduleKey('kisara-app-attendance'));
        $this->assertSame('pilot', ModuleAccess::moduleKey('kisara-app-pilot'));
        $this->assertNull(ModuleAccess::moduleKey('mail'));
        $this->assertNull(ModuleAccess::moduleKey('kisara-app-'));
        $this->assertSame(['kisara-app-attendance'], ModuleAccess::moduleApps(['workspace', 'kisara-app-attendance', 'mail']));
    }

    public function test_open_to_all_and_participant_are_enabled_with_their_stage(): void
    {
        $out = ModuleAccess::present([
            'kisara-app-attendance' => ['allowed' => true, 'stage' => 3],
            'kisara-app-pilot' => ['allowed' => true, 'stage' => 1],
        ]);

        $this->assertSame([
            ['key' => 'attendance', 'enabled' => true, 'stage' => 3],
            ['key' => 'pilot', 'enabled' => true, 'stage' => 1],
        ], $out);
    }

    public function test_kill_switch_and_every_denial_are_disabled_without_stage(): void
    {
        $out = ModuleAccess::present([
            'kisara-app-attendance' => ['allowed' => false, 'reason' => 'kill_switch', 'stage' => null],
            'kisara-app-pilot' => ['allowed' => false, 'reason' => 'not_participant', 'stage' => 2],
        ]);

        $this->assertSame([
            ['key' => 'attendance', 'enabled' => false, 'stage' => null],
            ['key' => 'pilot', 'enabled' => false, 'stage' => null],
        ], $out);
    }

    public function test_unknown_or_non_module_apps_never_leak_into_the_answer(): void
    {
        $this->assertSame([], ModuleAccess::present(['mail' => ['allowed' => true, 'stage' => 3]]));
        $this->assertSame([], ModuleAccess::present([]));
    }

    public function test_version_code_accepts_positive_integers_and_falls_back_to_zero(): void
    {
        $this->assertSame(42, ModuleAccess::versionCode(42));
        $this->assertSame(42, ModuleAccess::versionCode('42'));
        $this->assertSame(0, ModuleAccess::versionCode(null));
        $this->assertSame(0, ModuleAccess::versionCode('abc'));
        $this->assertSame(0, ModuleAccess::versionCode(-5));
    }
}
