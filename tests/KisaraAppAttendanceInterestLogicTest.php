<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\AttendanceInterest;
use Nawasara\AsnPortal\Support\KisaraAppSettingsRules as Rules;
use Nawasara\AsnPortal\Support\KisaraAppTeasers;
use Nawasara\AsnPortal\Support\KisaraAppUsagePresenter;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * "Presensi segera hadir" teaser and ASN interest (FR-26, D-13): the admin
 * switch, the `teasers` field of /me, the interest endpoints and the count
 * on the usage section.
 */
class KisaraAppAttendanceInterestLogicTest extends TestCase
{
    private const SUB = '0b6f1c2e-1111-4a2b-9c3d-000000000001';

    // --- `teasers` on /me -------------------------------------------------

    public function test_teaser_shows_when_switch_on_and_module_not_listed(): void
    {
        $this->assertTrue(KisaraAppTeasers::attendanceVisible(true, [['key' => 'pilot', 'enabled' => true, 'stage' => 1]]));
        $this->assertTrue(KisaraAppTeasers::attendanceVisible(true, []));
    }

    public function test_teaser_shows_when_switch_on_and_module_closed(): void
    {
        $this->assertTrue(KisaraAppTeasers::attendanceVisible(true, [['key' => 'attendance', 'enabled' => false, 'stage' => null]]));
    }

    public function test_teaser_hidden_when_module_open_for_the_asn(): void
    {
        $this->assertFalse(KisaraAppTeasers::attendanceVisible(true, [['key' => 'attendance', 'enabled' => true, 'stage' => 1]]));
    }

    public function test_teaser_hidden_when_switch_off(): void
    {
        $this->assertFalse(KisaraAppTeasers::attendanceVisible(false, []));
        $this->assertFalse(KisaraAppTeasers::attendanceVisible(false, [['key' => 'attendance', 'enabled' => false, 'stage' => null]]));
    }

    public function test_teasers_encode_as_the_app_contract(): void
    {
        $this->assertSame('{}', json_encode(KisaraAppTeasers::present(null)), 'always an object, never [] or null');
        $this->assertSame('{"attendance":{"interested":false}}', json_encode(KisaraAppTeasers::present(false)));
        $this->assertSame('{"attendance":{"interested":true}}', json_encode(KisaraAppTeasers::present(true)));
    }

    public function test_me_adds_teasers_and_checks_interest_only_when_visible(): void
    {
        $controller = file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/MeController.php');
        $this->assertStringContainsString("'teasers' =>", $controller);
        $this->assertMatchesRegularExpression('#KisaraAppTeasers::attendanceVisible\([^;]*\$modules\)#', $controller);
    }

    // --- log lines never carry the raw sub -----------------------------------

    public function test_sub_hash_is_stable_short_and_not_the_sub(): void
    {
        $hash = KisaraAppTeasers::subHash(self::SUB, 'secret-a');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $hash);
        $this->assertSame($hash, KisaraAppTeasers::subHash(self::SUB, 'secret-a'));
        $this->assertNotSame($hash, KisaraAppTeasers::subHash(self::SUB, 'secret-b'), 'keyed, so a list of subs cannot be hashed to match');
        $this->assertStringNotContainsString($hash, self::SUB);
    }

    public function test_record_logs_created_once_and_unchanged_after(): void
    {
        $log = new InterestMemoryLogger();
        $rows = [];
        $insert = function (string $sub) use (&$rows): bool {
            if (isset($rows[$sub])) {
                return false;
            }
            $rows[$sub] = true;

            return true;
        };

        $this->assertTrue(AttendanceInterest::recordWith($log, self::SUB, 'k', $insert));
        $this->assertFalse(AttendanceInterest::recordWith($log, self::SUB, 'k', $insert));

        $this->assertCount(1, $rows);
        $this->assertSame(['attendance_interest.recorded', 'attendance_interest.recorded'], array_column($log->lines, 'message'));
        $this->assertSame(['created', 'unchanged'], array_column(array_column($log->lines, 'context'), 'outcome'));
        $this->assertNoRawSub($log);
    }

    public function test_cancel_logs_removed_or_unchanged(): void
    {
        $log = new InterestMemoryLogger();

        $this->assertTrue(AttendanceInterest::cancelWith($log, self::SUB, 'k', fn (string $sub) => 1));
        $this->assertFalse(AttendanceInterest::cancelWith($log, self::SUB, 'k', fn (string $sub) => 0));

        $this->assertSame(['attendance_interest.cancelled', 'attendance_interest.cancelled'], array_column($log->lines, 'message'));
        $this->assertSame(['removed', 'unchanged'], array_column(array_column($log->lines, 'context'), 'outcome'));
        $this->assertNoRawSub($log);
    }

    // --- routes and controller -------------------------------------------------

    public function test_interest_routes_live_in_the_kisara_app_group(): void
    {
        $routes = file_get_contents(__DIR__.'/../routes/kisara-app.php');

        $this->assertMatchesRegularExpression("#Route::put\('/teasers/attendance/interest', \[AttendanceInterestController::class, 'store'\]\)#", $routes);
        $this->assertMatchesRegularExpression("#Route::delete\('/teasers/attendance/interest', \[AttendanceInterestController::class, 'destroy'\]\)#", $routes);
    }

    public function test_controller_answers_404_when_switch_is_off_and_204_otherwise(): void
    {
        $controller = file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/AttendanceInterestController.php');

        $this->assertStringContainsString('attendanceTeaser()', $controller);
        $this->assertStringContainsString('404', $controller);
        $this->assertStringContainsString('204', $controller);
        $this->assertDoesNotMatchRegularExpression("#'sub'\s*=>#", $controller, 'no raw sub in log context');
    }

    public function test_migration_keeps_one_row_per_sub(): void
    {
        $files = glob(__DIR__.'/../database/migrations/*_create_nawasara_kisara_app_attendance_interests_table.php');
        $this->assertCount(1, $files);
        $this->assertGreaterThan('2026_12_04_100007', basename($files[0]), 'numbered after the existing migrations');

        $migration = file_get_contents($files[0]);
        $this->assertStringContainsString("->unique('sub'", $migration);
        $this->assertStringContainsString("timestamp('created_at')", $migration);
    }

    // --- admin switch -------------------------------------------------------------

    public function test_switch_defaults_off_without_a_row(): void
    {
        $this->assertSame(['value' => false, 'source' => 'config'], Rules::resolve([], [])[Rules::ATTENDANCE_TEASER]);
    }

    public function test_stored_switch_wins_and_garbage_falls_back_to_off(): void
    {
        $this->assertSame(['value' => true, 'source' => 'database'], Rules::resolve([Rules::ATTENDANCE_TEASER => '1'], [])[Rules::ATTENDANCE_TEASER]);
        $this->assertSame(['value' => false, 'source' => 'database'], Rules::resolve([Rules::ATTENDANCE_TEASER => '0'], [])[Rules::ATTENDANCE_TEASER]);
        $this->assertSame(['value' => false, 'source' => 'config'], Rules::resolve([Rules::ATTENDANCE_TEASER => 'yes please'], [])[Rules::ATTENDANCE_TEASER]);
    }

    public function test_switch_values_parse_strictly(): void
    {
        $this->assertTrue(Rules::parseSwitch('1'));
        $this->assertTrue(Rules::parseSwitch(true));
        $this->assertFalse(Rules::parseSwitch('0'));
        $this->assertFalse(Rules::parseSwitch(false));
        foreach (['', 'on', 'true', '2', null, 1, []] as $bad) {
            $this->assertNull(Rules::parseSwitch($bad), var_export($bad, true));
        }
    }

    public function test_switch_change_needs_a_reason_like_the_version_settings(): void
    {
        $this->assertNull(Rules::validateReason('Uji minat sebelum rapat'));
        $this->assertSame('Alasan wajib diisi.', Rules::validateReason('  '));
        $this->assertSame('Alasan wajib diisi.', Rules::validateReason(null));
        $this->assertNotNull(Rules::validateReason(str_repeat('a', 201)));
        $this->assertNull(Rules::validateReason(str_repeat('a', 200)));
    }

    public function test_settings_save_of_the_switch_is_audited(): void
    {
        $service = file_get_contents(__DIR__.'/../src/Services/KisaraApp/AppSettings.php');
        $this->assertMatchesRegularExpression('#function saveAttendanceTeaser\(bool \$on, string \$reason, \?int \$userId\): bool#', $service);
        $this->assertStringContainsString('Rules::ATTENDANCE_TEASER', $service);
    }

    // --- usage count ----------------------------------------------------------------

    public function test_usage_shows_interest_as_a_total_only(): void
    {
        $out = KisaraAppUsagePresenter::present(['total' => 0, 'active' => 0], 0, [], '42');
        $this->assertSame(42, $out['attendance_interest']);

        $this->assertSame(0, KisaraAppUsagePresenter::present(['total' => 0, 'active' => 0], 0, [])['attendance_interest']);
    }

    private function assertNoRawSub(InterestMemoryLogger $log): void
    {
        foreach ($log->lines as $line) {
            $this->assertStringNotContainsString(self::SUB, json_encode($line));
            $this->assertArrayNotHasKey('sub', $line['context']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $line['context']['sub_hash']);
        }
    }
}

class InterestMemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}
