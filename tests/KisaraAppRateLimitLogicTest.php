<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\KisaraAppRateLimit;
use PHPUnit\Framework\TestCase;

/** The per-account limit on /kisara-app/* (NFR-S02: 60 per minute per sub, configurable). */
class KisaraAppRateLimitLogicTest extends TestCase
{
    public function test_default_is_60_per_minute(): void
    {
        $this->assertSame(60, KisaraAppRateLimit::DEFAULT_PER_MINUTE);
        $this->assertSame(60, KisaraAppRateLimit::perMinute(null));
        $this->assertSame(60, KisaraAppRateLimit::perMinute(0));
        $this->assertSame(60, KisaraAppRateLimit::perMinute(-5));
        $this->assertSame(60, KisaraAppRateLimit::perMinute('abc'));
    }

    public function test_configured_value_wins(): void
    {
        $this->assertSame(120, KisaraAppRateLimit::perMinute(120));
        $this->assertSame(30, KisaraAppRateLimit::perMinute('30'));
    }

    public function test_bucket_is_per_sub_and_falls_back_to_ip(): void
    {
        $this->assertSame('kisara-app:sub-1', KisaraAppRateLimit::key('sub-1', '192.0.2.1'));
        $this->assertSame('kisara-app-ip:192.0.2.1', KisaraAppRateLimit::key(null, '192.0.2.1'));
        $this->assertSame('kisara-app-ip:192.0.2.1', KisaraAppRateLimit::key('', '192.0.2.1'));
        $this->assertNotSame(KisaraAppRateLimit::key('sub-1', '192.0.2.1'), KisaraAppRateLimit::key('sub-2', '192.0.2.1'));
    }

    public function test_config_and_limiter_use_the_60_default(): void
    {
        $config = file_get_contents(__DIR__.'/../config/nawasara-asn-portal.php');
        $this->assertStringContainsString("env('KISARA_APP_RATE_PER_MINUTE', 60)", $config);

        $provider = file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString("KisaraAppRateLimit::perMinute(config('nawasara-asn-portal.kisara_app.rate_limit_per_minute'))", $provider);
        $this->assertStringContainsString('KisaraAppRateLimit::key(', $provider);
    }

    public function test_tte_hourly_limits_default_to_ten_per_account(): void
    {
        $this->assertSame(10, KisaraAppRateLimit::perHourOr(null, 10));
        $this->assertSame(10, KisaraAppRateLimit::perHourOr('0', 10));
        $this->assertSame(10, KisaraAppRateLimit::perHourOr('abc', 10));
        $this->assertSame(4, KisaraAppRateLimit::perHourOr('4', 10));

        $config = file_get_contents(__DIR__.'/../config/nawasara-asn-portal.php');
        $this->assertStringContainsString("env('KISARA_APP_TTE_VERIFY_PER_HOUR', 10)", $config);
        $this->assertStringContainsString("env('KISARA_APP_TTE_STATUS_PER_HOUR', 10)", $config);

        $routes = file_get_contents(__DIR__.'/../routes/kisara-app.php');
        $this->assertStringContainsString("throttle:nawasara-kisara-app-tte-verify", $routes);
        $this->assertStringContainsString("throttle:nawasara-kisara-app-tte-status", $routes);
    }
}
