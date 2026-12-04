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
        $this->assertSame('presensi', ModuleAccess::moduleKey('kisara-app-presensi'));
        $this->assertSame('uji-coba', ModuleAccess::moduleKey('kisara-app-uji-coba'));
        $this->assertNull(ModuleAccess::moduleKey('mail'));
        $this->assertNull(ModuleAccess::moduleKey('kisara-app-'));
        $this->assertSame(['kisara-app-presensi'], ModuleAccess::moduleApps(['workspace', 'kisara-app-presensi', 'mail']));
    }

    public function test_open_to_all_and_participant_are_enabled_with_their_stage(): void
    {
        $out = ModuleAccess::present([
            'kisara-app-presensi' => ['allowed' => true, 'stage' => 3],
            'kisara-app-uji-coba' => ['allowed' => true, 'stage' => 1],
        ]);

        $this->assertSame([
            ['key' => 'presensi', 'enabled' => true, 'stage' => 3],
            ['key' => 'uji-coba', 'enabled' => true, 'stage' => 1],
        ], $out);
    }

    public function test_kill_switch_and_every_denial_are_disabled_without_stage(): void
    {
        $out = ModuleAccess::present([
            'kisara-app-presensi' => ['allowed' => false, 'reason' => 'kill_switch', 'stage' => null],
            'kisara-app-uji-coba' => ['allowed' => false, 'reason' => 'not_participant', 'stage' => 2],
        ]);

        $this->assertSame([
            ['key' => 'presensi', 'enabled' => false, 'stage' => null],
            ['key' => 'uji-coba', 'enabled' => false, 'stage' => null],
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
