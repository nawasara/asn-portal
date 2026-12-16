<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Notification;
use Nawasara\AsnPortal\Services\KeycloakDirectory;
use Nawasara\AsnPortal\Support\CredentialSummary;
use Nawasara\AsnPortal\Support\Tte\TteHomeState;

/**
 * The "Perlu perhatian" list of GET /kisara-app/home (FR-06).
 *
 * Two layers. The gather methods read one source each and return null when
 * that source fails (logged, never thrown), so one broken dependency drops
 * only its own item. compose() is pure: it turns what was gathered into the
 * items, in a fixed order, and is what the tests cover.
 *
 * Item shape (contract/kisara-app/home.json):
 * {kind, title, body, action: {route, label}}. Titles and bodies are
 * Indonesian UI text; routes are app routes, not URLs.
 *
 * Open PIC alerts (`pic_alert_open`) come from PicAlertListener::openCountFor
 * (firing uptime alerts on the caller's sites).
 *
 * The TTE warning (`tte_warning`, FR-37) comes from the `tte` block the
 * controller builds (TteHomeState::block), passed in so /home reads the TTE
 * state once.
 */
class AttentionBuilder
{
    public const KIND_PASSKEY_MISSING = 'security_passkey_missing';

    public const KIND_2FA_OFF = 'security_2fa_off';

    public const KIND_VPN_EXPIRING = 'vpn_expiring';

    public const KIND_NOTICE_UNACKNOWLEDGED = 'security_notice_unacknowledged';

    public const KIND_PIC_ALERT_OPEN = 'pic_alert_open';

    /** A VPN account counts as expiring this many days before its end. */
    public const VPN_WARN_DAYS = 14;

    /** A new-login notice without an ack answer counts for this many days. */
    public const NOTICE_WINDOW_DAYS = 7;

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public function __construct(
        private readonly KeycloakDirectory $directory,
        private readonly PicAlertListener $picAlerts,
    ) {}

    /**
     * @param  array<string, mixed>|null  $tte  TteHomeState::block() of the caller, null when unknown
     * @return list<array{kind: string, title: string, body: string, action: array{route: string, label: string}}>
     */
    public function forUser(string $sub, ?array $tte = null): array
    {
        return self::compose(
            $this->gather('credentials', fn () => $this->securitySummary($sub)),
            $this->gather('vpn', fn () => $this->vpnAccounts($sub)),
            $this->gather('notices', fn () => $this->unacknowledgedNotices($sub)),
            $this->gather('pic_alerts', fn () => $this->picAlerts->openCountFor($sub)),
            $tte,
        );
    }

    /**
     * Pure. A null input means "unknown, skip" (source failed or absent).
     *
     * @param  array{passkeys: int, authenticators: int}|null  $security  counts from CredentialSummary::summarize
     * @param  list<array{days_left: ?int, expires_at: ?string}>|null  $vpn  the caller's live VPN accounts
     * @param  int|null  $notices  recent security.new_login notices without an ack answer
     * @param  int|null  $picAlerts  open PIC alerts
     * @param  array<string, mixed>|null  $tte  TteHomeState::block()
     * @return list<array{kind: string, title: string, body: string, action: array{route: string, label: string}}>
     */
    public static function compose(?array $security, ?array $vpn, ?int $notices, ?int $picAlerts, ?array $tte = null): array
    {
        $items = [];

        if ($security !== null && ($security['passkeys'] ?? 0) === 0) {
            $items[] = self::item(self::KIND_PASSKEY_MISSING, 'Belum ada passkey', 'Daftarkan passkey agar masuk lebih aman.', '/account/security', 'Atur keamanan');
        }

        if ($security !== null && ($security['authenticators'] ?? 0) === 0) {
            $items[] = self::item(self::KIND_2FA_OFF, 'Verifikasi dua langkah mati', 'Nyalakan agar akun tidak mudah diambil alih.', '/account/security', 'Nyalakan');
        }

        $soonest = $vpn === null ? null : self::soonestExpiring($vpn);
        if ($soonest !== null) {
            $items[] = self::item(self::KIND_VPN_EXPIRING, self::vpnTitle($soonest['days_left']), self::vpnBody($soonest['expires_at']), '/account/services/vpn', 'Lihat VPN');
        }

        $tteItem = TteHomeState::attentionItem($tte);
        if ($tteItem !== null) {
            $items[] = $tteItem;
        }

        if ($notices !== null && $notices > 0) {
            $items[] = self::item(
                self::KIND_NOTICE_UNACKNOWLEDGED,
                'Kabar keamanan belum ditindak',
                $notices === 1 ? 'Ada kabar keamanan yang perlu Anda baca.' : "Ada {$notices} kabar keamanan yang perlu Anda baca.",
                '/inbox',
                'Buka kabar',
            );
        }

        if ($picAlerts !== null && $picAlerts > 0) {
            $items[] = self::item(
                self::KIND_PIC_ALERT_OPEN,
                'Peringatan layanan masih terbuka',
                $picAlerts === 1 ? 'Satu layanan Anda membutuhkan tindakan PIC.' : "{$picAlerts} layanan Anda membutuhkan tindakan PIC.",
                '/account/services/sites-servers',
                'Lihat layanan',
            );
        }

        return $items;
    }

    /**
     * The live account that ends first within the warning window; accounts
     * already expired or without an end date are not "expiring".
     *
     * @param  list<array{days_left: ?int, expires_at: ?string}>  $accounts
     * @return array{days_left: int, expires_at: ?string}|null
     */
    public static function soonestExpiring(array $accounts): ?array
    {
        $due = array_values(array_filter(
            $accounts,
            fn (array $a) => is_int($a['days_left'] ?? null) && $a['days_left'] >= 0 && $a['days_left'] <= self::VPN_WARN_DAYS,
        ));

        usort($due, fn (array $a, array $b) => $a['days_left'] <=> $b['days_left']);

        return $due[0] ?? null;
    }

    public static function vpnTitle(int $daysLeft): string
    {
        return $daysLeft === 0 ? 'VPN berakhir hari ini' : "VPN berakhir {$daysLeft} hari lagi";
    }

    /** "Ajukan perpanjangan sebelum 8 Des." with the date in WIB, or a generic line without a date. */
    public static function vpnBody(?string $expiresAt): string
    {
        if ($expiresAt === null) {
            return 'Ajukan perpanjangan sebelum masa berlaku habis.';
        }

        $date = (new \DateTimeImmutable($expiresAt))->setTimezone(new \DateTimeZone('Asia/Jakarta'));

        return 'Ajukan perpanjangan sebelum '.$date->format('j').' '.self::MONTHS[(int) $date->format('n') - 1].'.';
    }

    /** @return array{kind: string, title: string, body: string, action: array{route: string, label: string}} */
    private static function item(string $kind, string $title, string $body, string $route, string $label): array
    {
        return ['kind' => $kind, 'title' => $title, 'body' => $body, 'action' => ['route' => $route, 'label' => $label]];
    }

    /** Run one source; a failure is logged (no identity) and becomes null. */
    private function gather(string $source, callable $read): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            Log::warning('kisara_app.home source failed, item skipped', ['source' => $source, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @return array{passkeys: int, authenticators: int} */
    private function securitySummary(string $sub): array
    {
        // Same source and counting as SecurityController::security().
        $summary = CredentialSummary::summarize($this->directory->credentials($sub), true);

        return ['passkeys' => $summary['passkeys'], 'authenticators' => $summary['authenticators']];
    }

    /**
     * Same ownership rule as VpnController (users.keycloak_id = sub). The
     * Opnsense package is optional: without it there is nothing to warn about.
     *
     * @return list<array{days_left: ?int, expires_at: ?string}>|null
     */
    private function vpnAccounts(string $sub): ?array
    {
        $model = \Nawasara\Opnsense\Models\OpnsenseVpnAccount::class;

        if (! class_exists($model)) {
            return null;
        }

        return $model::query()
            ->whereHas('user', fn ($q) => $q->where('keycloak_id', $sub))
            ->where('status', '!=', $model::STATUS_REVOKED)
            ->whereNotNull('expires_at')
            ->get()
            ->map(fn ($a) => ['days_left' => $a->daysUntilExpiry(), 'expires_at' => $a->expires_at?->toIso8601String()])
            ->values()
            ->all();
    }

    /**
     * A recent new-login notice the ASN has not answered ("Ini saya" /
     * "Bukan saya", POST /notifications/{id}/ack). Reading it is not enough:
     * the point is that someone decided whether the sign-in was theirs.
     */
    private function unacknowledgedNotices(string $sub): int
    {
        return Notification::query()
            ->inboxOf($sub)
            ->where('type', 'security.new_login')
            ->whereNull('acked_at')
            ->where('created_at', '>=', now()->subDays(self::NOTICE_WINDOW_DAYS))
            ->count();
    }
}
