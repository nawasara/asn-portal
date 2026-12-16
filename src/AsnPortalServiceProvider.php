<?php

namespace Nawasara\AsnPortal;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Nawasara\AsnPortal\Http\Api\AppIconController;
use Nawasara\AsnPortal\Http\Middleware\RequireLoginApprovalToken;
use Nawasara\AsnPortal\Livewire\App\Section\Table;
use Nawasara\AsnPortal\Support\ClientList;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Nawasara\AsnPortal\Support\KisaraAppDirectory;
use Nawasara\AsnPortal\Support\KisaraAppRateLimit;
use Symfony\Component\Finder\Finder;

/**
 * Backend for the ASN account portal (asn.ponorogo.go.id).
 *
 * API only. The portal is an Astro app that talks to Nawasara for every piece
 * of data and every action; it holds no credentials to other systems and no
 * content of its own (docs/plan/persiapan-nawasara-akun-asn.md, "Prinsip").
 */
class AsnPortalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nawasara-asn-portal.php', 'nawasara-asn-portal');

        $this->app->singleton(Services\KeycloakDirectory::class);
        $this->app->singleton(Services\KisaraAccess::class);

        // The push provider behind Kisara Mobile notifications: the app's own
        // Firebase project, Vault group `fcm-kisara` (T-42, ends D-10).
        $this->app->singleton(Services\KisaraApp\PushSender::class, fn () => new Services\KisaraApp\FcmPushSender(new Services\KisaraApp\KisaraFcmChannel));

        // BSrE Esign Client (Cek TTE): credentials read from Vault group
        // `esign` on each call, so a rotation in the panel applies at once.
        $this->app->singleton(Services\Tte\EsignClient::class, fn ($app) => new Services\Tte\EsignClient(
            $app->make(\Illuminate\Http\Client\Factory::class),
            fn () => [
                'url' => \Nawasara\Vault\Facades\Vault::get(Services\Tte\EsignClient::VAULT_GROUP, 'url'),
                'username' => \Nawasara\Vault\Facades\Vault::get(Services\Tte\EsignClient::VAULT_GROUP, 'username'),
                'password' => \Nawasara\Vault\Facades\Vault::get(Services\Tte\EsignClient::VAULT_GROUP, 'password'),
            ],
            $app->make('log'),
        ));

        // Codes are HMAC'd with the app key, so a cache dump alone does not
        // reveal them.
        $this->app->bind(Services\OtpChallenge::class, fn ($app) => new Services\OtpChallenge(
            $app['cache']->store(),
            (string) $app['config']->get('app.key'),
            (int) config('nawasara-asn-portal.otp.ttl_minutes', 15),
            (int) config('nawasara-asn-portal.otp.max_sends', 3),
            (int) config('nawasara-asn-portal.otp.send_window_minutes', 10),
            (int) config('nawasara-asn-portal.otp.max_verify_attempts', 5),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'nawasara-asn-portal');

        $this->registerLivewire();
        $this->registerRateLimiters();
        $this->registerSchedule();
        $this->registerPicAlertListeners();
        $this->registerAlertRules();
        $this->registerApiScopes();
        $this->registerApiRoutes();
    }

    /**
     * Auto-discover Livewire components under src/Livewire.
     *
     * Alias = nawasara-asn-portal.<kebab-path>, so Livewire/App/Section/Table.php
     * becomes nawasara-asn-portal.app.section.table.
     */
    protected function registerLivewire(): void
    {
        $base = __DIR__.'/Livewire';

        if (! is_dir($base)) {
            return;
        }

        foreach ((new Finder)->files()->in($base)->name('*.php') as $file) {
            $relative = Str::of($file->getRelativePathname())
                ->replace(['/', '\\'], '\\')
                ->replace('.php', '');

            $class = 'Nawasara\\AsnPortal\\Livewire\\'.$relative;

            if (! class_exists($class)) {
                continue;
            }

            $alias = 'nawasara-asn-portal.'.Str::of($relative)
                ->explode('\\')
                ->map(fn ($segment) => Str::kebab($segment))
                ->implode('.');

            Livewire::component($alias, $class);
        }
    }

    /**
     * Guarded on class_exists rather than declaring routes unconditionally:
     * the route middleware aliases come from nawasara/api, and without it the
     * routes would fail at request time instead of simply not existing.
     */
    protected function registerApiRoutes(): void
    {
        // Icons sit outside the throttled public group: one OPD office shares
        // one IP, and every portal page load pulls every icon at once.
        Route::get(Table::iconRoutePrefix().'/{file}', AppIconController::class)
            ->where('file', Table::ICON_FILE_PATTERN)
            ->name('nawasara-asn-portal.icon');

        if (! class_exists(\Nawasara\Api\ApiServiceProvider::class)) {
            return;
        }

        $prefix = (string) config('nawasara-api.route.prefix', 'api/v1').'/asn-portal';

        // One id or a comma list (e.g. the web portal plus the Kisara app).
        // Laravel splits middleware parameters on commas, so the list reaches
        // api.client as several arguments. Empty yields "api.client:" with no
        // client, which the middleware treats as reject-all. Unconfigured
        // means closed.
        $client = ClientList::middlewareArgument((string) config('nawasara-asn-portal.client_id', ''));

        Route::prefix($prefix.'/account')
            ->middleware(['api', 'api.staff.identity', 'api.client:'.$client, 'throttle:nawasara-asn-portal'])
            ->name('nawasara-asn-portal.account.')
            ->group(__DIR__.'/../routes/account.php');

        // Kisara Mail gets its own group and its own client: it must not be
        // able to call the account routes above, and vice versa. Same rule
        // as above: no client configured means the group rejects everything.
        $mailClient = trim((string) config('nawasara-asn-portal.mail_client_id', ''));

        Route::prefix($prefix.'/mail')
            ->middleware(['api', 'api.staff.identity', 'api.client:'.$mailClient, 'throttle:nawasara-asn-portal-mail'])
            ->name('nawasara-asn-portal.mail.')
            ->group(__DIR__.'/../routes/mail.php');

        // Kisara Mail's server (push watcher), with its own nws_ token. Kept
        // apart from /mail: those routes act as a signed-in user, this one
        // answers yes/no for users who are not signed in.
        Route::prefix($prefix.'/mail-service')
            ->middleware(['api', 'api.auth', 'api.log', 'throttle:nawasara-asn-portal-mail-service'])
            ->name('nawasara-asn-portal.mail-service.')
            ->group(__DIR__.'/../routes/mail-service.php');

        // SIMAS Hebat's server pushes staff changes (email) with its own
        // nws_ token. Separate scope from every other caller.
        Route::prefix($prefix.'/staff')
            ->middleware(['api', 'api.auth', 'scope:asn-portal.staff.email.write', 'api.log', 'throttle:nawasara-asn-portal-staff'])
            ->name('nawasara-asn-portal.staff.')
            ->group(__DIR__.'/../routes/staff.php');

        // Kisara mobile app, no token: version gate and support link. Registered
        // BEFORE the token group below, same prefix, so the open route is not
        // caught by api.staff.identity.
        Route::prefix((string) config('nawasara-api.route.prefix', 'api/v1').'/kisara-app/public')
            ->middleware(['api', 'throttle:nawasara-kisara-app-public'])
            ->name('nawasara-asn-portal.kisara-app-public.')
            ->group(__DIR__.'/../routes/kisara-app-public.php');

        // Kisara mobile app (client `kisara-android`): its own group and
        // client, so the app cannot reach account or mail routes and vice
        // versa. No client configured means the group rejects everything.
        $appClient = trim((string) config('nawasara-asn-portal.kisara_app.client_id', ''));

        Route::prefix((string) config('nawasara-api.route.prefix', 'api/v1').'/kisara-app')
            ->middleware(['api', 'api.staff.identity', 'api.client:'.$appClient, 'throttle:nawasara-kisara-app'])
            ->name('nawasara-asn-portal.kisara-app.')
            ->group(__DIR__.'/../routes/kisara-app.php');

        // Sign-in approval for Keycloak (FR-27, NFR-S12): its own nws_ token
        // and scope, never a user token. Keycloak waits 2 seconds at most.
        Route::prefix((string) config('nawasara-api.route.prefix', 'api/v1').'/login-approval')
            ->middleware(['api', 'api.auth', 'scope:asn-portal.login-approval', RequireLoginApprovalToken::class, 'throttle:nawasara-login-approval'])
            ->name('nawasara-asn-portal.login-approval.')
            ->group(__DIR__.'/../routes/login-approval.php');

        // Shared Kisara endpoints (9-dot launcher), outside /asn-portal: the
        // three products ask for "the Kisara menu", not for a portal page.
        // Scope and rate limit are set per route in routes/kisara.php.
        Route::prefix((string) config('nawasara-api.route.prefix', 'api/v1').'/kisara')
            ->middleware(['api', 'api.auth', 'api.log'])
            ->name('nawasara-asn-portal.kisara.')
            ->group(__DIR__.'/../routes/kisara.php');

        // Registered BEFORE the open public group: same prefix, and these
        // routes need the server token, not just a rate limit.
        Route::prefix($prefix.'/public/mfa-reset')
            ->middleware(['api', 'api.auth', 'scope:asn-portal.mfa.reset', 'api.log', 'throttle:nawasara-asn-portal-mfa'])
            ->name('nawasara-asn-portal.mfa-reset.')
            ->group(__DIR__.'/../routes/mfa-reset.php');

        Route::prefix($prefix.'/public')
            ->middleware(['api', 'throttle:nawasara-asn-portal-public'])
            ->name('nawasara-asn-portal.public.')
            ->group(__DIR__.'/../routes/public.php');
    }

    /**
     * Scope for the portal server's own nws_ token. Registered before the
     * routes, or the scope cannot be assigned to a token at all and the
     * routes reject everything (reference_nawasara_api_scope).
     */
    protected function registerApiScopes(): void
    {
        if (! class_exists(\Nawasara\Api\Support\ScopeRegistry::class)) {
            return;
        }

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.mfa.reset',
            'Reset verifikasi dua langkah ASN tanpa login (kirim + verifikasi kode). Hanya untuk server Akun ASN; jangan digabung dengan scope lain.',
        );

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.mail.holdings',
            'Periksa apakah ASN masih memegang mailbox (ya/tidak per pasangan). Hanya untuk server Kisara Mail (watcher pemberitahuan).',
        );

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.mail.notify',
            'Beri tahu aplikasi Kisara bahwa ada email baru di sebuah mailbox (jumlah saja, tanpa subjek dan pengirim). Hanya untuk server Kisara Mail (watcher); terpisah dari holdings.',
        );

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.launcher.read',
            'Daftar menu 9 titik Kisara untuk satu ASN (per NIP), sudah disaring Akses Layanan Kisara. Untuk server Akun Kisara, Kisara Mail, dan Kisara Workspace.',
        );

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.access.read',
            'Apakah seorang ASN (per NIP) boleh memakai satu layanan Kisara (?app=mail, workspace, ...) saat ini, dan tahap pilotnya. Untuk server layanan Kisara (Kisara Mail). Read-only, tanpa data pribadi.',
        );

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.login-approval',
            'Buat, baca, dan batalkan permintaan persetujuan masuk lewat aplikasi Kisara (FR-27). Hanya untuk Keycloak (simashebat-authenticator); wajib IP allow-list, jangan digabung dengan scope lain.',
        );

        $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class)->register(
            'asn-portal.staff.email.write',
            'Perbarui email akun Kisara ASN berdasarkan NIP, saat email diubah di SIMAS Hebat. Hanya untuk server SIMAS Hebat; wajib IP allow-list, jangan digabung dengan scope lain.',
        );
    }

    /**
     * Account routes are limited per USER (`sub`), not per IP: a whole OPD
     * office reaches us from one public address, and a per-IP limit would let
     * one busy office lock out its own staff. Public routes have no user, so
     * they are limited per IP.
     */
    protected function registerRateLimiters(): void
    {
        RateLimiter::for('nawasara-asn-portal', function (Request $request) {
            $sub = $request->attributes->get('staff_sub');

            return Limit::perMinute((int) config('nawasara-asn-portal.rate_limit_per_minute', 60))
                ->by(is_string($sub) && $sub !== '' ? 'asn-portal:'.$sub : 'asn-portal-ip:'.$request->ip());
        });

        // Kisara mobile app: per employee (sub), 60 per minute by default (NFR-S02).
        RateLimiter::for('nawasara-kisara-app', function (Request $request) {
            $sub = $request->attributes->get('staff_sub');

            return Limit::perMinute(KisaraAppRateLimit::perMinute(config('nawasara-asn-portal.kisara_app.rate_limit_per_minute')))
                ->by(KisaraAppRateLimit::key(is_string($sub) ? $sub : null, (string) $request->ip()));
        });

        // ASN directory (FR-28, NFR-S14): 30 per minute per employee, its own
        // bucket, so browsing the directory cannot be used to page through it fast.
        RateLimiter::for('nawasara-kisara-app-directory', function (Request $request) {
            $sub = $request->attributes->get('staff_sub');

            return Limit::perMinute(KisaraAppDirectory::perMinute(config('nawasara-asn-portal.kisara_app.directory.rate_limit_per_minute')))
                ->by(KisaraAppDirectory::rateLimitKey(is_string($sub) ? $sub : null, (string) $request->ip()));
        });

        // Cek TTE (FR-36, FR-37): per employee per hour, one bucket each. A
        // verification can hold a PHP worker and the Esign Client for 90 s.
        // The reminder (FR-37b) is 5 an hour: every attempt, a NIK that does
        // not match included, so NIKs cannot be tried against BSrE quickly.
        foreach (['verify' => 10, 'status' => 10, 'reminder' => 5] as $tteAction => $tteDefault) {
            RateLimiter::for('nawasara-kisara-app-tte-'.$tteAction, function (Request $request) use ($tteAction, $tteDefault) {
                $sub = $request->attributes->get('staff_sub');

                return Limit::perHour(KisaraAppRateLimit::perHourOr(config('nawasara-asn-portal.kisara_app.tte.'.$tteAction.'_per_hour'), $tteDefault))
                    ->by('kisara-app-tte-'.$tteAction.':'.(is_string($sub) && $sub !== '' ? $sub : 'ip:'.$request->ip()));
            });
        }

        // Test notification: 3 per hour per employee. Each one reaches real phones.
        RateLimiter::for('nawasara-kisara-app-test-notification', function (Request $request) {
            $sub = $request->attributes->get('staff_sub');

            return Limit::perHour(3)->by(is_string($sub) && $sub !== '' ? 'kisara-app-test:'.$sub : 'kisara-app-test-ip:'.$request->ip());
        });

        // Sign-in approval: one caller (Keycloak), keyed by its API token, not
        // its IP (a cluster has several). One POST per sign-in that passes the
        // password step plus a poll every 2 s while it waits; the per-account
        // rules (pause, resend) cap abuse, this only bounds the caller.
        RateLimiter::for('nawasara-login-approval', function (Request $request) {
            $token = $request->attributes->get('api_token');

            return Limit::perMinute(Rules::rateLimitPerMinute(config('nawasara-asn-portal.kisara_app.login_approval.rate_limit_per_minute')))
                ->by(Rules::rateLimitKey(is_object($token) && isset($token->id) ? (int) $token->id : null, (string) $request->ip()));
        });

        // Kisara mobile app, public config: no token, so per IP.
        RateLimiter::for('nawasara-kisara-app-public', fn (Request $request) => Limit::perMinute((int) config('nawasara-asn-portal.kisara_app.public_rate_limit_per_minute', 60))
            ->by('kisara-app-public:'.$request->ip()));

        // Kisara Mail checks mailbox ownership on behalf of the user and
        // caches it for 60 s, so a normal session stays far below this.
        // One caller (the Kisara Mail watcher, once a minute); generous but bounded.
        RateLimiter::for('nawasara-asn-portal-mail-service', fn (Request $request) => Limit::perMinute(30)->by('asn-portal-mail-service:'.$request->ip()));

        RateLimiter::for('nawasara-asn-portal-mail', function (Request $request) {
            $sub = $request->attributes->get('staff_sub');

            return Limit::perMinute((int) config('nawasara-asn-portal.mail_rate_limit_per_minute', 120))
                ->by(is_string($sub) && $sub !== '' ? 'asn-portal-mail:'.$sub : 'asn-portal-mail-ip:'.$request->ip());
        });

        // Keyed on the REAL requester (forwarded by the portal server), not
        // the server's own address, which is the same for everybody.
        RateLimiter::for('nawasara-asn-portal-mfa', function (Request $request) {
            return Limit::perMinute((int) config('nawasara-asn-portal.mfa_reset_rate_per_minute', 10))
                ->by('asn-portal-mfa:'.\Nawasara\AsnPortal\Support\ClientIp::from($request));
        });

        // One caller (SIMAS Hebat), one call per email edit made by a person.
        // Enough for a busy morning of edits, small enough that a leaked
        // token cannot rewrite thousands of accounts in a few minutes.
        RateLimiter::for('nawasara-asn-portal-staff', fn (Request $request) => Limit::perMinute((int) config('nawasara-asn-portal.staff_rate_limit_per_minute', 30))->by('asn-portal-staff:'.$request->ip()));

        RateLimiter::for('nawasara-asn-portal-launcher', fn (Request $request) => Limit::perMinute((int) config('nawasara-asn-portal.launcher.rate_limit_per_minute', 300))->by('asn-portal-launcher:'.$request->ip()));

        // Callers are app servers (Kisara Mail first), each asking about
        // every signed-in person about once a minute: limited per caller IP.
        RateLimiter::for('nawasara-asn-portal-access', fn (Request $request) => Limit::perMinute((int) config('nawasara-asn-portal.access.rate_limit_per_minute', 600))->by('asn-portal-access:'.$request->ip()));

        RateLimiter::for('nawasara-asn-portal-public', function (Request $request) {
            return Limit::perMinute((int) config('nawasara-asn-portal.public_rate_limit_per_minute', 120))
                ->by('asn-portal-public:'.$request->ip());
        });
    }

    /**
     * Mailbox-opening rows are kept one year (FSD FR-05), then removed. The
     * rest of the portal audit keeps the activity log's own retention.
     * $schedule->call(), not command(): see AGENTS.md §7.
     */
    /**
     * Alert rules for Kisara Mail's health. Guarded: nawasara/alerting is
     * optional for this package. registerOrReplaceRule survives a provider
     * reload during deploy.
     */
    protected function registerAlertRules(): void
    {
        if (! class_exists(\Nawasara\Alerting\Facades\Alerter::class)) {
            return;
        }

        \Nawasara\Alerting\Facades\Alerter::registerOrReplaceRule(\Nawasara\Alerting\Models\AlertRule::make([
            'key' => \Nawasara\AsnPortal\Services\KisaraMailHealth::RULE_IMAP,
            'severity' => 'critical',
            'category' => 'infrastructure',
            'cooldown_minutes' => 30,
            'description' => 'Kisara Mail gagal masuk ke mail server (Ryder) melebihi ambang',
            'subject_template' => '[{severity}] Kisara Mail: {context.pct}% login IMAP gagal ({context.failures}/{context.attempts}) dalam {context.minutes} menit',
        ]));

        \Nawasara\Alerting\Facades\Alerter::registerOrReplaceRule(\Nawasara\Alerting\Models\AlertRule::make([
            'key' => \Nawasara\AsnPortal\Services\KisaraMailHealth::RULE_UNREACHABLE,
            'severity' => 'warning',
            'category' => 'infrastructure',
            'cooldown_minutes' => 30,
            'description' => 'Penghitung kesehatan Kisara Mail tidak dapat dibaca',
            'subject_template' => '[{severity}] Kisara Mail tidak menjawab pemeriksaan kesehatan',
        ]));
    }

    /**
     * `pic.alert` notices from nawasara/alerting events. Listening on a class
     * name needs no autoload, so this is a no-op without that package.
     */
    protected function registerPicAlertListeners(): void
    {
        Event::listen('Nawasara\Alerting\Events\AlertFired', [Services\KisaraApp\PicAlertListener::class, 'handleFired']);
        Event::listen('Nawasara\Alerting\Events\AlertResolved', [Services\KisaraApp\PicAlertListener::class, 'handleResolved']);
    }

    protected function registerSchedule(): void
    {
        $this->app->booted(function () {
            if (! $this->app->runningInConsole()) {
                return;
            }

            $this->app->make(Schedule::class)
                ->call(function () {
                    $removed = app(\Nawasara\AsnPortal\Services\PortalAudit::class)->pruneMailboxOpens();
                    \Illuminate\Support\Facades\Log::info('asn-portal: mailbox-open audit pruned', ['removed' => $removed]);
                })
                ->name('nawasara-asn-portal:prune-mailbox-opens')
                ->dailyAt('03:40')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // Kisara Mobile inbox retention (KISARA_APP_NOTIFICATION_RETENTION_DAYS).
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraApp\NotificationCleanup::class)->run())
                ->name('nawasara-asn-portal:prune-kisara-app-notifications')
                ->dailyAt('03:50')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // New sign-in detector (FR-14, D-08 a). Sub-minute: schedule:run
            // stays alive for the minute and fires it twice. The lock expires
            // after 2 minutes so a crashed run cannot block it for long.
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraApp\NewLoginDetector::class)->run())
                ->name('nawasara-asn-portal:kisara-app-new-login')
                ->everyThirtySeconds()
                ->withoutOverlapping(2);

            // Known sign-ins not seen for window_days (90) are forgotten.
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraApp\KnownLoginCleanup::class)->run())
                ->name('nawasara-asn-portal:prune-kisara-app-known-logins')
                ->dailyAt('03:55')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // Push devices not seen for KISARA_APP_DEVICE_STALE_DAYS (35) are deleted (SR-01).
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraApp\DeviceCleanup::class)->run())
                ->name('nawasara-asn-portal:prune-kisara-app-devices')
                ->dailyAt('04:00')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // Sign-in approval requests (FR-27): stale pending -> expired,
            // rows older than 30 days deleted (the admin counts cover 30 days).
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraApp\LoginApprovalCleanup::class)->run())
                ->name('nawasara-asn-portal:prune-kisara-app-login-approvals')
                ->dailyAt('04:05')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // Cek TTE statistics older than 90 days (FR-38).
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\Tte\TteUsage::class)->prune())
                ->name('nawasara-asn-portal:prune-kisara-app-tte-checks')
                ->dailyAt('04:10')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // TTE expiry reminders (FR-37b): weekly re-read of the end dates
            // from BSrE (Monday 02:30 WIB, gentle), daily notices at 07:05 WIB.
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\Tte\TteReminderRefresher::class)->run())
                ->name('nawasara-asn-portal:refresh-tte-reminders')
                ->weeklyOn(1, '02:30')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(180);

            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\Tte\TteReminderNotifier::class)->run())
                ->name('nawasara-asn-portal:notify-tte-reminders')
                ->dailyAt('07:05')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // PDFs left in Livewire's temporary directory by the admin Cek TTE
            // page (abandoned uploads), deleted after 15 minutes.
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\Tte\TteAdminUploads::class)->purge())
                ->name('nawasara-asn-portal:purge-tte-admin-uploads')
                ->everyFiveMinutes()
                ->withoutOverlapping(5);

            // VPN expiry notices at 14 and 3 days left (FR-15), once a day in WIB.
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraApp\VpnExpiryNotifier::class)->run())
                ->name('nawasara-asn-portal:kisara-app-vpn-expiry')
                ->dailyAt('07:00')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(30);

            // Kisara Mail health; does nothing until KISARA_MAIL_METRICS_URL is set.
            $this->app->make(Schedule::class)
                ->call(fn () => app(\Nawasara\AsnPortal\Services\KisaraMailHealth::class)->check())
                ->name('nawasara-asn-portal:kisara-mail-health')
                ->everyFiveMinutes()
                ->withoutOverlapping(5);
        });
    }
}
