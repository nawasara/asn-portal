<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Nawasara\AsnPortal\Services\KisaraApp\LoginApprovalPlace;
use Nawasara\AsnPortal\Services\KisaraApp\LoginApprovals;
use Nawasara\AsnPortal\Support\KisaraAppDevice;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Nawasara\AsnPortal\Support\KisaraAppLoginApprovalView as View;
use PHPUnit\Framework\TestCase;

/**
 * Hardening of sign-in approval after review (FR-27, NFR-S12, NFR-O05):
 * the Keycloak caller's limiter and token shape, the place lookup that
 * keeps the IP out of logs and cache keys, push before place, one decision
 * at a time per account, and the screen-lock flag parsing.
 */
class KisaraAppLoginApprovalHardeningLogicTest extends TestCase
{
    // --- 1. limiter keyed by the API token, sized for the peak -----------

    public function test_rate_limit_is_keyed_by_the_api_token_not_the_ip(): void
    {
        $this->assertSame('login-approval:token:7', Rules::rateLimitKey(7, '10.0.0.1'));
        $this->assertSame(Rules::rateLimitKey(7, '10.0.0.1'), Rules::rateLimitKey(7, '10.0.0.2'), 'one Keycloak behind several IPs is one caller');
        $this->assertSame('login-approval:ip:10.0.0.1', Rules::rateLimitKey(null, '10.0.0.1'));
    }

    public function test_rate_limit_default_covers_the_peak_and_is_overridable(): void
    {
        $this->assertSame(6000, Rules::rateLimitPerMinute(null));
        $this->assertSame(6000, Rules::rateLimitPerMinute('0'));
        $this->assertSame(9000, Rules::rateLimitPerMinute('9000'));
        $this->assertSame(9000, Rules::rateLimitPerMinute(9000));
    }

    public function test_limiter_uses_the_token_and_the_new_default(): void
    {
        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString("Rules::rateLimitKey(", $provider);
        $this->assertStringNotContainsString("->by('login-approval:'.\$request->ip())", $provider);
    }

    // --- 2. dedicated token: allow-list and this scope only ---------------

    public function test_token_must_have_an_ip_allow_list_and_only_this_scope(): void
    {
        $this->assertTrue(Rules::dedicatedToken(['10.1.1.5'], ['asn-portal.login-approval']));
        $this->assertFalse(Rules::dedicatedToken(null, ['asn-portal.login-approval']), 'no allow-list');
        $this->assertFalse(Rules::dedicatedToken([], ['asn-portal.login-approval']), 'empty allow-list');
        $this->assertFalse(Rules::dedicatedToken(['', ' '], ['asn-portal.login-approval']), 'blank entries only');
        $this->assertFalse(Rules::dedicatedToken(['10.1.1.5'], ['asn-portal.login-approval', 'asn-portal.mail.notify']), 'extra scope');
        $this->assertFalse(Rules::dedicatedToken(['10.1.1.5'], []), 'no scope');
        $this->assertFalse(Rules::dedicatedToken(['10.1.1.5'], ['*']), 'wildcard');
    }

    public function test_keycloak_group_runs_the_dedicated_token_middleware(): void
    {
        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertMatchesRegularExpression("#'scope:asn-portal\\.login-approval', RequireLoginApprovalToken::class#", $provider);
        $this->assertFileExists(__DIR__.'/../src/Http/Middleware/RequireLoginApprovalToken.php');
    }

    // --- 3. place lookup without the IP in logs or cache keys --------------

    public function test_place_cache_key_holds_no_ip(): void
    {
        $key = LoginApprovalPlace::cacheKey('203.0.113.9', 'secret');
        $this->assertStringNotContainsString('203.0.113.9', $key);
        $this->assertSame($key, LoginApprovalPlace::cacheKey('203.0.113.9', 'secret'), 'stable');
        $this->assertNotSame($key, LoginApprovalPlace::cacheKey('203.0.113.10', 'secret'));
        $this->assertNotSame($key, LoginApprovalPlace::cacheKey('203.0.113.9', 'other'), 'keyed with the app secret');
    }

    public function test_place_label_from_the_provider_answer(): void
    {
        $this->assertSame('sekitar Ponorogo', LoginApprovalPlace::labelFrom(['country' => 'ID', 'city' => 'Ponorogo'], 'ID'));
        $this->assertSame('Singapore, SG', LoginApprovalPlace::labelFrom(['country' => 'SG', 'city' => 'Singapore'], 'ID'));
        $this->assertNull(LoginApprovalPlace::labelFrom(['bogon' => true], 'ID'));
        $this->assertNull(LoginApprovalPlace::labelFrom([], 'ID'));
    }

    public function test_place_lookup_never_logs_the_ip_and_does_not_use_the_secscan_geolocator(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/LoginApprovalPlace.php');
        $this->assertStringNotContainsString("'ip' =>", $source);
        $this->assertStringNotContainsString('IpGeolocator', $source);
        $this->assertStringNotContainsString('getMessage', $source, 'exception text may carry the URL with the IP');

        $service = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/LoginApprovals.php');
        $this->assertStringNotContainsString('IpLocator', $service);
    }

    // --- 4. push first, then the place --------------------------------------

    public function test_push_goes_out_before_the_place_lookup(): void
    {
        $service = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/LoginApprovals.php');
        $body = substr($service, (int) strpos($service, 'public function afterCreate('));
        $push = strpos($body, 'pushToTokens(');
        $place = strpos($body, '->place->label(');
        $this->assertNotFalse($push);
        $this->assertNotFalse($place);
        $this->assertLessThan($place, $push);
    }

    public function test_place_lookup_timeout_is_short(): void
    {
        $this->assertLessThanOrEqual(1, LoginApprovalPlace::TIMEOUT_SECONDS);
    }

    // --- 5. one decision at a time per account --------------------------------

    public function test_work_runs_inside_the_account_lock_and_releases_it(): void
    {
        $lock = new FakeLock(true);
        $result = LoginApprovals::serialized($lock, fn () => 'created', fn () => 'busy');

        $this->assertSame('created', $result);
        $this->assertSame(['block', 'work', 'release'], $lock->calls);
    }

    public function test_busy_lock_falls_back_without_running_the_work(): void
    {
        $lock = new FakeLock(false);
        $ran = false;
        $result = LoginApprovals::serialized($lock, function () use (&$ran) {
            $ran = true;

            return 'created';
        }, fn () => 'busy');

        $this->assertSame('busy', $result);
        $this->assertFalse($ran);
    }

    public function test_lock_is_released_when_the_work_throws(): void
    {
        $lock = new FakeLock(true);
        try {
            LoginApprovals::serialized($lock, fn () => throw new \RuntimeException('db'), fn () => 'busy');
            $this->fail('expected exception');
        } catch (\RuntimeException) {
        }
        $this->assertSame('release', end($lock->calls));
    }

    public function test_create_takes_the_account_lock(): void
    {
        $service = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/LoginApprovals.php');
        $this->assertStringContainsString('Cache::lock(\'login-approval:\'.$sub', $service);
    }

    // --- 6. no access-log row per status poll ----------------------------------

    public function test_status_polls_are_not_written_to_the_access_log(): void
    {
        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $start = (int) strpos($provider, "'/login-approval')");
        $group = substr($provider, $start, (int) strpos($provider, '->group(', $start) - $start);
        $this->assertStringNotContainsString("'api.log'", $group);

        $routes = (string) file_get_contents(__DIR__.'/../routes/login-approval.php');
        $this->assertMatchesRegularExpression("#Route::post\\('/challenges'[^;]*->middleware\\('api\\.log'\\)#", $routes);
        $this->assertMatchesRegularExpression("#Route::delete\\('/challenges/\\{id\\}'[^;]*->middleware\\('api\\.log'\\)#", $routes);
        $this->assertDoesNotMatchRegularExpression("#Route::get\\('/challenges/\\{id\\}'[^;]*api\\.log#", $routes);
    }

    // --- 7. screen-lock flag parsing ---------------------------------------------

    public function test_screen_lock_flag_parses_like_a_boolean(): void
    {
        $this->assertTrue(KisaraAppDevice::screenLock(true));
        $this->assertTrue(KisaraAppDevice::screenLock('true'));
        $this->assertTrue(KisaraAppDevice::screenLock('1'));
        $this->assertTrue(KisaraAppDevice::screenLock(1));
        $this->assertFalse(KisaraAppDevice::screenLock(false));
        $this->assertFalse(KisaraAppDevice::screenLock('false'), 'the string "false" is not true');
        $this->assertFalse(KisaraAppDevice::screenLock('0'));
        $this->assertFalse(KisaraAppDevice::screenLock(0));
    }

    public function test_screen_lock_flag_missing_or_odd_is_unknown(): void
    {
        $this->assertNull(KisaraAppDevice::screenLock(null));
        $this->assertNull(KisaraAppDevice::screenLock(''));
        $this->assertNull(KisaraAppDevice::screenLock('maybe'));
        $this->assertNull(KisaraAppDevice::screenLock(['true']));
    }

    public function test_device_controller_uses_the_parser(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/DeviceController.php');
        $this->assertStringContainsString('KisaraAppDevice::screenLock(', $controller);
        $this->assertStringNotContainsString("(bool) \$data['has_screen_lock']", $controller);
    }

    // --- 8. usage counts that could not be read -----------------------------------

    public function test_usage_shows_unavailable_instead_of_zeros(): void
    {
        $summary = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/UsageSummary.php');
        $this->assertMatchesRegularExpression('#private function loginApprovals\(\): \?array#', $summary);

        $view = (string) file_get_contents(__DIR__.'/../resources/views/livewire/pages/kisara-app/section/usage.blade.php');
        $this->assertStringContainsString('Jumlah persetujuan masuk sedang tidak tersedia', $view);
    }

    // --- 9. pause notice built from the rule constants -------------------------------

    public function test_duration_reads_in_indonesian(): void
    {
        $this->assertSame('1 jam', View::duration(3600));
        $this->assertSame('2 jam', View::duration(7200));
        $this->assertSame('30 menit', View::duration(1800));
        $this->assertSame('90 menit', View::duration(5400));
    }

    public function test_pause_notice_follows_the_rule_constants(): void
    {
        $body = View::pauseNotice()['body'];
        $this->assertStringContainsString(Rules::PAUSE_DENIALS.' permintaan', $body);
        $this->assertStringContainsString('dalam '.View::duration(Rules::PAUSE_WINDOW_SECONDS), $body);
        $this->assertStringContainsString('Selama '.View::duration(Rules::PAUSE_SECONDS), $body);

        $source = (string) file_get_contents(__DIR__.'/../src/Support/KisaraAppLoginApprovalView.php');
        $this->assertStringNotContainsString("'Ada 3 permintaan", $source);
    }

    // --- 10. defer() needs Laravel 11+ ----------------------------------------------------

    public function test_composer_requires_laravel_11_or_12(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true);
        $this->assertSame('^11.0|^12.0', $composer['require']['illuminate/support']);
    }
}

/** Lock double: block() succeeds or times out; records the order of calls. */
class FakeLock implements Lock
{
    /** @var list<string> */
    public array $calls = [];

    public function __construct(private readonly bool $free) {}

    public function get($callback = null)
    {
        return $this->free;
    }

    public function block($seconds, $callback = null)
    {
        $this->calls[] = 'block';
        if (! $this->free) {
            throw new LockTimeoutException;
        }
        if ($callback === null) {
            return true;
        }
        try {
            $this->calls[] = 'work';

            return $callback();
        } finally {
            $this->release();
        }
    }

    public function release()
    {
        $this->calls[] = 'release';

        return true;
    }

    public function owner()
    {
        return 'test';
    }

    public function forceRelease()
    {
        $this->calls[] = 'release';
    }
}
