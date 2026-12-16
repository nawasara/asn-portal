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
}
