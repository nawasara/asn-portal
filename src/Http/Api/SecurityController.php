<?php

namespace Nawasara\AsnPortal\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\IpLocator;
use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppRevoker;
use Nawasara\AsnPortal\Services\KeycloakDirectory;
use Nawasara\AsnPortal\Services\PortalAudit;
use Nawasara\AsnPortal\Services\SecurityNotifier;
use Nawasara\AsnPortal\Support\ActivityPresenter;
use Nawasara\AsnPortal\Support\ClientIp;
use Nawasara\AsnPortal\Support\CredentialSummary;
use Nawasara\AsnPortal\Support\PhoneNumber;
use Nawasara\AsnPortal\Support\SessionPresenter;

/**
 * Profile, sign-in methods, devices and activity of the signed-in civil
 * servant. Every Keycloak call uses the caller's own `sub`; ids from the
 * request (credential, session) are checked against the caller's own list.
 */
class SecurityController extends Controller
{
    public function __construct(
        protected KeycloakDirectory $directory,
        protected PortalAudit $audit,
        protected SecurityNotifier $notifier,
        protected KisaraAppRevoker $revoker,
    ) {}

    /** GET /account/profile */
    public function profile(Request $request): JsonResponse
    {
        $user = $this->directory->user($this->sub($request));

        if ($user === null) {
            return $this->unavailable();
        }

        $whatsapp = KeycloakDirectory::attribute($user, KeycloakDirectory::ATTR_WHATSAPP);

        return response()->json(['data' => [
            'name' => trim(($user['firstName'] ?? '').' '.($user['lastName'] ?? '')) ?: null,
            'username' => $user['username'] ?? null,
            'email' => $user['email'] ?? null,
            'email_verified' => (bool) ($user['emailVerified'] ?? false),
            'whatsapp' => PhoneNumber::mask($whatsapp),
            'whatsapp_verified_at' => KeycloakDirectory::attribute($user, KeycloakDirectory::ATTR_WHATSAPP_VERIFIED_AT),
            'employment' => $this->employment($user['username'] ?? null),
        ]]);
    }

    /** GET /account/security */
    public function security(Request $request): JsonResponse
    {
        $sub = $this->sub($request);
        $user = $this->directory->user($sub);

        if ($user === null) {
            return $this->unavailable();
        }

        $hasRecovery = ! empty($user['email']) || KeycloakDirectory::attribute($user, KeycloakDirectory::ATTR_WHATSAPP) !== null;

        // Jumlah sesi hanya pelengkap ringkasan: bila daftar sesi gagal
        // dimuat, ringkasan tetap tampil dengan jumlah null, bukan 0.
        try {
            $sessionCount = count($this->directory->sessions($sub));
        } catch (\RuntimeException) {
            $sessionCount = null;
        }

        return response()->json([
            'data' => CredentialSummary::summarize($this->directory->credentials($sub), $hasRecovery, (bool) config('nawasara-asn-portal.keycloak.backup_codes', false))
                + ['sessions' => $sessionCount],
        ]);
    }

    /** GET /account/credentials */
    public function credentials(Request $request): JsonResponse
    {
        return response()->json([
            'data' => CredentialSummary::present($this->directory->credentials($this->sub($request))),
        ]);
    }

    /** PATCH /account/credentials/{id} — rename */
    public function renameCredential(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:60']]);
        $sub = $this->sub($request);

        if (! CredentialSummary::owns($this->directory->credentials($sub), $id)) {
            return $this->notFound();
        }

        if (! $this->directory->renameCredential($sub, $id, trim($data['label']))) {
            return $this->unavailable();
        }

        $this->audit->record('credential_renamed', $sub, ClientIp::from($request), ['credential_id' => $id]);

        return response()->json(['data' => ['id' => $id, 'label' => trim($data['label'])]]);
    }

    /** DELETE /account/credentials/{id} — behind api.recent-auth */
    public function removeCredential(Request $request, string $id): JsonResponse
    {
        $sub = $this->sub($request);
        $credentials = $this->directory->credentials($sub);

        $blocked = CredentialSummary::removalBlockedReason($credentials, $id);

        if ($blocked === 'not_found') {
            return $this->notFound();
        }

        if ($blocked === 'last_authenticator') {
            return response()->json(['error' => [
                'code' => 'last_authenticator',
                'message' => 'Verifikasi dua langkah wajib untuk akun ASN. Tambahkan autentikator lain dulu, atau pakai "Ganti perangkat".',
            ]], 409);
        }

        if (! $this->directory->deleteCredential($sub, $id)) {
            return $this->unavailable();
        }

        $type = collect(CredentialSummary::present($credentials))->firstWhere('id', $id)['type'] ?? 'credential';
        $this->audit->record('credential_removed', $sub, ClientIp::from($request), ['credential_id' => $id, 'type' => $type]);
        $this->notifier->alert($this->email($sub), 'Cara masuk dihapus dari akun Anda', [
            'Satu cara masuk ('.$this->typeLabel($type).') baru saja dihapus lewat Akun Kisara.',
            'Waktu: '.now('Asia/Jakarta')->translatedFormat('j F Y H:i').' WIB.',
        ]);

        return response()->json(null, 204);
    }

    /** GET /account/sessions */
    public function sessions(Request $request, IpLocator $locator): JsonResponse
    {
        try {
            $sessions = $this->directory->sessions($this->sub($request));
        } catch (\RuntimeException) {
            // Daftar kosong di sini akan terbaca "tidak ada perangkat lain".
            return $this->unavailable();
        }

        return response()->json([
            'data' => SessionPresenter::present(
                $sessions,
                $this->directory->appNames(),
                $this->sid($request),
                $this->devices($request),
                $locator->places(array_column($sessions, 'ipAddress')),
            ),
        ]);
    }

    /** Browser/OS per session; see KeycloakDirectory::devices(). */
    protected function devices(Request $request): array
    {
        $issuer = $request->attributes->get('staff_claims')['iss'] ?? null;
        $token = $request->bearerToken();

        return is_string($issuer) && is_string($token) ? $this->directory->devices($issuer, $token) : [];
    }

    /** DELETE /account/sessions/{id} */
    public function revokeSession(Request $request, string $id): JsonResponse
    {
        $sub = $this->sub($request);

        try {
            $sessions = $this->directory->sessions($sub);
        } catch (\RuntimeException) {
            return $this->unavailable();
        }

        if (! SessionPresenter::owns($sessions, $id)) {
            return $this->notFound();
        }

        $session = collect($sessions)->firstWhere('id', $id);

        if (! $this->directory->endSession($session)) {
            return $this->unavailable();
        }

        $this->audit->record('session_revoked', $sub, ClientIp::from($request), ['session_id' => $id]);
        $this->revoker->revokeSessions($sub, [$id]);

        return response()->json(null, 204);
    }

    /** POST /account/sessions/logout-others — behind api.recent-auth */
    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $sub = $this->sub($request);
        $current = $this->sid($request);
        $revoked = 0;
        $failed = 0;
        $endedIds = [];

        try {
            $sessions = $this->directory->sessions($sub);
        } catch (\RuntimeException) {
            // Tidak melapor "0 dikeluarkan" saat sebenarnya tidak tahu.
            return $this->unavailable();
        }

        foreach ($sessions as $session) {
            $id = $session['id'] ?? null;

            // Sesi pemanggil sendiri dilewati. Aplikasi lain di peramban yang
            // sama berbagi id sesi SSO itu, jadi ikut tetap masuk.
            if (! is_string($id) || $id === $current) {
                continue;
            }

            if ($this->directory->endSession($session)) {
                $revoked++;
                $endedIds[] = $id;
            } else {
                $failed++;
            }
        }

        $this->audit->record('other_sessions_revoked', $sub, ClientIp::from($request), ['count' => $revoked, 'failed' => $failed]);

        // All phones but the caller's when everything ended; otherwise only
        // the phones whose session really ended (a failed one still works).
        $failed === 0
            ? $this->revoker->revokeOthers($sub, $current)
            : $this->revoker->revokeSessions($sub, $endedIds);

        if ($revoked > 0) {
            $this->notifier->alert($this->email($sub), 'Anda keluar dari perangkat lain', [
                "{$revoked} sesi lain dikeluarkan dari akun Anda lewat Akun Kisara.",
            ]);
        }

        // Sebagian gagal: jangan laporkan selesai. Laptop yang hilang bisa
        // justru yang gagal; pegawai perlu tahu untuk mencoba lagi.
        if ($failed > 0) {
            return response()->json(['error' => [
                'code' => 'partially_revoked',
                'message' => "{$revoked} sesi dikeluarkan, {$failed} belum berhasil. Silakan coba lagi.",
            ], 'data' => ['revoked' => $revoked, 'failed' => $failed]], 503);
        }

        return response()->json(['data' => ['revoked' => $revoked, 'failed' => 0]]);
    }

    /** GET /account/activity */
    public function activity(Request $request, IpLocator $locator): JsonResponse
    {
        $sub = $this->sub($request);
        $days = (int) config('nawasara-asn-portal.activity_days', 90);

        $items = ActivityPresenter::merge(
            $this->directory->events($sub, $days),
            $this->audit->eventsFor($sub, $days),
            $this->directory->appNames(),
        );

        // Located for failed sign-ins only: those are what a person checks
        // ("was that me?"), and the feed holds up to 100 entries that would
        // otherwise each cost a first-time lookup.
        $failures = array_filter($items, fn (array $e) => $e['kind'] === 'failure');
        $places = $locator->places(array_column($failures, 'ip'));

        foreach ($items as &$item) {
            $place = $item['kind'] === 'failure' && $item['ip'] !== null ? ($places[$item['ip']] ?? null) : null;
            $item['location'] = $place['label'] ?? null;
            $item['unusual_location'] = $place['unusual'] ?? false;
        }
        unset($item);

        return response()->json([
            'data' => $items,
            'meta' => ['days' => $days],
        ]);
    }

    /**
     * Employment data, when the registry knows this NIP (synced from
     * SimasHebat for staff that have a panel account). Null otherwise: the
     * token carries no employment data, and guessing is worse than blank.
     *
     * @return array<string, ?string>|null
     */
    protected function employment(?string $nip): ?array
    {
        if (! is_string($nip) || preg_match('/^\d{18}$/', $nip) !== 1
            || ! \Illuminate\Support\Facades\Schema::hasTable('nawasara_registry_employees')) {
            return null;
        }

        $row = \Illuminate\Support\Facades\DB::table('nawasara_registry_employees')->where('nip', $nip)->first();

        if ($row === null) {
            return null;
        }

        $unit = null;

        if (isset($row->unit_id) && \Illuminate\Support\Facades\Schema::hasTable('nawasara_registry_units')) {
            $unit = \Illuminate\Support\Facades\DB::table('nawasara_registry_units')->where('id', $row->unit_id)->value('name');
        }

        return [
            'position' => $row->nama_jabatan ?? null,
            'position_type' => $row->jenis_jabatan ?? null,
            'employment_type' => $row->jenis_kepegawaian ?? null,
            'unit' => is_string($unit) ? $unit : null,
            'synced_at' => isset($row->simas_synced_at) ? \Illuminate\Support\Carbon::parse($row->simas_synced_at, 'UTC')->toIso8601ZuluString() : null,
        ];
    }

    protected function email(string $sub): ?string
    {
        $email = $this->directory->user($sub)['email'] ?? null;

        return is_string($email) ? $email : null;
    }

    protected function typeLabel(string $type): string
    {
        return match ($type) {
            'passkey' => 'passkey',
            'totp' => 'aplikasi autentikator',
            'security_key' => 'kunci keamanan',
            'backup_codes' => 'kode cadangan',
            default => 'cara masuk',
        };
    }

    protected function sub(Request $request): string
    {
        return (string) $request->attributes->get('staff_sub');
    }

    protected function sid(Request $request): ?string
    {
        $sid = $request->attributes->get('staff_claims')['sid'] ?? null;

        return is_string($sid) ? $sid : null;
    }

    protected function notFound(): JsonResponse
    {
        return response()->json(['error' => ['code' => 'not_found', 'message' => 'Tidak ditemukan.']], 404);
    }

    /**
     * Keycloak did not answer as expected. 503, not 500: it is a dependency
     * being unavailable, and the portal can say "coba lagi".
     */
    protected function unavailable(): JsonResponse
    {
        return response()->json(['error' => [
            'code' => 'identity_unavailable',
            'message' => 'Layanan akun sedang tidak dapat dihubungi. Silakan coba lagi.',
        ]], 503);
    }
}
