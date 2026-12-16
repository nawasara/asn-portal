<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Support\Tte\TteLabels;
use PHPUnit\Framework\TestCase;

/**
 * Cek TTE wiring that has no runtime test here (no Laravel app in this
 * suite): Vault group, routes, permission, menu, admin labels.
 */
class TteWiringLogicTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(__DIR__.'/../'.$path);
    }

    public function test_client_reads_the_esign_vault_group(): void
    {
        $this->assertSame('esign', EsignClient::VAULT_GROUP);
        $provider = self::read('src/AsnPortalServiceProvider.php');
        foreach (['url', 'username', 'password'] as $key) {
            $this->assertStringContainsString("Vault::get(Services\\Tte\\EsignClient::VAULT_GROUP, '{$key}')", $provider);
        }
    }

    public function test_app_routes_and_admin_page_are_registered_with_their_guards(): void
    {
        $this->assertStringContainsString("Route::post('/tte/verify', [TteController::class, 'verify'])", self::read('routes/kisara-app.php'));
        $this->assertStringContainsString("Route::post('/tte/status', [TteController::class, 'status'])", self::read('routes/kisara-app.php'));
        $this->assertStringContainsString("PermissionMiddleware::using('asn-portal.tte.check')", self::read('routes/web.php'));
        $this->assertStringContainsString("'asn-portal.tte.check'", self::read('src/Database/Seeders/PermissionSeeder.php'));
        $this->assertStringContainsString("'permission' => 'asn-portal.tte.check'", self::read('config/menu.php'));
        foreach (['Index.php', 'Section/Verify.php', 'Section/StatusCheck.php', 'Section/Usage.php'] as $file) {
            $this->assertStringContainsString("authorize('asn-portal.tte.check')", self::read('src/Livewire/Tte/'.$file), $file);
        }
    }

    public function test_every_bsre_status_has_an_admin_label(): void
    {
        foreach (['ISSUE', 'EXPIRED', 'RENEW', 'WAITING_FOR_VERIFICATION', 'NEW', 'NO_CERTIFICATE', 'NOT_REGISTERED', 'SUSPEND', 'REVOKE'] as $status) {
            $this->assertArrayHasKey($status, TteLabels::STATUSES);
        }
        $this->assertSame('Status lain (ODD)', TteLabels::status('ODD'));
        $this->assertSame('BSrE tidak terjangkau', TteLabels::status('unavailable'));
        $this->assertSame('Sah', TteLabels::conclusion('VALID'));
        $this->assertSame('Tidak sah atau berubah (INVALID)', TteLabels::conclusion('INVALID'));
    }

    public function test_own_certificate_recording_is_off_unless_switched_on(): void
    {
        $this->assertStringContainsString("'record_own_certificate' => (bool) env('KISARA_APP_TTE_RECORD_OWN_CERT', false)", self::read('config/nawasara-asn-portal.php'));
        $controller = self::read('src/Http/Api/KisaraApp/TteController.php');
        $this->assertStringContainsString("! self::recordsOwnCertificate()", $controller, 'verify records only when on');
        $this->assertStringContainsString("TteHomeState::block(\$state, \$reminder, \$checkedAt ?? new \\DateTimeImmutable('now', new \\DateTimeZone('UTC')), self::recordsOwnCertificate())", $controller);
        $this->assertStringContainsString("config('nawasara-asn-portal.kisara_app.tte.record_own_certificate', false)", self::read('src/Http/Api/KisaraApp/HomeController.php'));
    }

    public function test_own_status_takes_no_input(): void
    {
        $controller = self::read('src/Http/Api/KisaraApp/TteController.php');
        $this->assertStringContainsString("array_keys(\$request->json()->all() + \$request->request->all()) !== []", $controller);
        $this->assertStringNotContainsString("json('nik')", $controller);
        $this->assertSame('Tanpa email dinas', TteLabels::status('NO_OFFICIAL_EMAIL'));
    }

    public function test_verification_takes_a_slot_before_reading_the_document(): void
    {
        $this->assertStringContainsString("env('KISARA_APP_TTE_VERIFY_SLOTS', 3)", self::read('config/nawasara-asn-portal.php'));

        $controller = self::read('src/Http/Api/KisaraApp/TteController.php');
        $this->assertLessThan(strpos($controller, '$this->readDocument('), strpos($controller, '$this->gate->acquire()'));
        $this->assertStringContainsString("'tte_busy'", $controller);
        $this->assertStringContainsString('->release()', $controller);

        $admin = self::read('src/Livewire/Tte/Section/Verify.php');
        $this->assertLessThan(strpos($admin, '$this->document->get()'), strpos($admin, '->acquire()'));
        $this->assertStringContainsString('->release()', $admin);
    }

    public function test_admin_sections_authorize_every_request_and_lock_their_results(): void
    {
        foreach (['Verify', 'StatusCheck', 'Usage'] as $section) {
            $source = self::read('src/Livewire/Tte/Section/'.$section.'.php');
            $this->assertMatchesRegularExpression('/public function boot\(\): void\s*\{\s*\$this->authorize\(\'asn-portal\.tte\.check\'\);/', $source, $section);
        }
        foreach (['Verify', 'StatusCheck'] as $section) {
            $source = self::read('src/Livewire/Tte/Section/'.$section.'.php');
            $this->assertMatchesRegularExpression('/#\[Locked\]\s*public \?array \$result/', $source, $section);
            $this->assertMatchesRegularExpression('/#\[Locked\]\s*public \?string \$failure/', $source, $section);
        }
    }

    public function test_admin_uploads_are_purged_on_a_schedule(): void
    {
        $provider = self::read('src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString('TteAdminUploads::class)->purge()', $provider);
        $this->assertStringContainsString("'nawasara-asn-portal:purge-tte-admin-uploads'", $provider);
    }

    public function test_reminder_routes_throttle_jobs_and_topic_are_wired(): void
    {
        $routes = self::read('routes/kisara-app.php');
        $this->assertStringContainsString("Route::post('/tte/reminder', [TteController::class, 'storeReminder'])", $routes);
        $this->assertStringContainsString("throttle:nawasara-kisara-app-tte-reminder", $routes);
        $this->assertStringContainsString("Route::delete('/tte/reminder', [TteController::class, 'destroyReminder'])", $routes);
        $this->assertStringContainsString("env('KISARA_APP_TTE_REMINDER_PER_HOUR', 5)", self::read('config/nawasara-asn-portal.php'));

        $provider = self::read('src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString("'reminder' => 5", $provider);
        $this->assertStringContainsString('TteReminderRefresher::class)->run()', $provider);
        $this->assertStringContainsString('TteReminderNotifier::class)->run()', $provider);

        $this->assertSame('security', \Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics::channelFor(\Nawasara\AsnPortal\Services\Tte\TteReminderNotifier::TOPIC));
        $this->assertTrue(\Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics::pushEnabled(\Nawasara\AsnPortal\Services\Tte\TteReminderNotifier::TOPIC, false), 'the ASN chose the reminder; it cannot be muted separately');
    }

    public function test_reminder_accepts_only_the_callers_nip_and_stores_the_nik_encrypted(): void
    {
        $controller = self::read('src/Http/Api/KisaraApp/TteController.php');
        $this->assertStringContainsString("TteProfile::belongsTo(\$answer['profile'], \$nip)", $controller);
        $this->assertStringContainsString("'nik_mismatch'", $controller);

        $store = self::read('src/Services/Tte/TteReminderStore.php');
        $this->assertStringContainsString("'nik_encrypted' => Crypt::encryptString(\$nik)", $store);
        $this->assertStringContainsString("['nik_encrypted', 'nik_last4', 'cert_not_after'", $store, 'only the encrypted NIK and its last four digits are written');
        $migration = self::read('database/migrations/2026_12_04_100013_create_nawasara_kisara_app_tte_reminders_table.php');
        $this->assertStringContainsString("\$table->text('nik_encrypted')", $migration);
        $this->assertStringNotContainsString("string('nik'", $migration, 'no plain NIK column');
    }
}
