<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Models\KisaraApp\LoginApproval;
use Nawasara\AsnPortal\Models\PortalApp;
use Nawasara\AsnPortal\Services\KisaraAccess;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Nawasara\AsnPortal\Support\KisaraAppLoginApprovalView as View;

/**
 * Sign-in approval (FR-27): the I/O around the pure rules in
 * KisaraAppLoginApproval. Keycloak creates, reads and cancels requests;
 * the app lists and answers them. Every status change is a conditional
 * update on `pending`, so a finished request never changes again and two
 * phones answering at once cannot both win.
 *
 * Logs (NFR-O05): login_approval.created / approved / denied / expired /
 * cancelled / throttled / skipped (reason) / pause_started, with sub,
 * client_id and request_id. The IP address is never logged, stored or used
 * as a cache key here; it is sent to the geolocation provider once (cached
 * under an HMAC) and only the coarse place label is kept.
 */
class LoginApprovals
{
    public function __construct(
        private readonly AppSettings $settings,
        private readonly KisaraAccess $access,
        private readonly LoginApprovalPlace $place,
        private readonly KisaraAppNotifier $notifier,
    ) {}

    /**
     * Keycloak's POST: decide, and on `offer` create the request. The push
     * and the place lookup run after the response (defer), so Keycloak's
     * 2-second budget only covers a few indexed queries and one insert.
     *
     * Decide and insert run under a per-account lock, so concurrent POSTs
     * for one account cannot together exceed the resend limit or slip past
     * a pause. A lock still held after 1 s means "use OTP this time" (204).
     *
     * @param  array{sub: string, client_id: string, ip: string, user_agent: ?string}  $input
     * @return array{outcome: string, reason: ?string, retry_after: ?int, id?: string, number?: int}
     */
    public function create(array $input, string $requestId): array
    {
        $sub = $input['sub'];

        return self::serialized(
            Cache::lock('login-approval:'.$sub, 5),
            fn () => $this->createLocked($input, $requestId),
            function () use ($input, $requestId) {
                Log::warning('login_approval.skipped', ['sub' => $input['sub'], 'client_id' => $input['client_id'], 'request_id' => $requestId, 'reason' => 'busy']);

                return ['outcome' => 'skipped', 'reason' => 'busy', 'retry_after' => null];
            },
        );
    }

    /**
     * Run `$work` while holding `$lock` (waiting at most 1 s for it), always
     * releasing it; `$onBusy` when the lock cannot be had in time.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  callable(): T  $onBusy
     * @return T
     */
    public static function serialized(Lock $lock, callable $work, callable $onBusy): mixed
    {
        try {
            return $lock->block(1, $work);
        } catch (LockTimeoutException) {
            return $onBusy();
        }
    }

    /** @param  array{sub: string, client_id: string, ip: string, user_agent: ?string}  $input */
    private function createLocked(array $input, string $requestId): array
    {
        $sub = $input['sub'];
        $now = Carbon::now();
        $context = ['sub' => $sub, 'client_id' => $input['client_id'], 'request_id' => $requestId];

        $devices = Device::query()
            ->where('sub', $sub)->whereNull('revoked_at')
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(\Nawasara\AsnPortal\Support\KisaraAppDevice::MAX_PER_SUB)
            ->get(['fcm_token', 'nip', 'app_version_code', 'has_screen_lock']);

        $recent = $this->recentOf($sub, $now);
        $minVersion = Rules::minVersion(config('nawasara-asn-portal.kisara_app.login_approval.min_version_code'));

        $decision = Rules::decide([
            'mode' => $this->settings->loginApprovalMode(),
            'in_pilot' => fn () => $this->inPilot($devices->pluck('nip')->all()),
            'reviewer' => $devices->contains(fn (Device $d) => $d->nip === KisaraAppIdentity::REVIEWER_NIP),
            'devices' => $devices->map(fn (Device $d) => [
                'app_version_code' => $d->app_version_code,
                'has_screen_lock' => $d->has_screen_lock,
            ])->values()->all(),
            'min_version' => $minVersion,
            'denials' => $recent['denials'],
            'created' => $recent['created'],
            'now' => $now->getTimestamp(),
        ]);

        if ($decision['outcome'] === 'skipped') {
            Log::info('login_approval.skipped', $context + ['reason' => $decision['reason']]);

            return $decision;
        }
        if ($decision['outcome'] === 'throttled') {
            Log::warning('login_approval.throttled', $context + ['reason' => $decision['reason'], 'retry_after' => $decision['retry_after']]);

            return $decision;
        }

        $challenge = Rules::challenge();
        $agent = View::parseUserAgent($input['user_agent']);

        $row = LoginApproval::create([
            'sub' => $sub,
            'client_id' => $input['client_id'],
            'number' => $challenge['number'],
            'choices' => $challenge['choices'],
            'status' => Rules::PENDING,
            'browser' => $agent['browser'],
            'os' => $agent['os'],
            'expires_at' => $now->copy()->addSeconds(Rules::TTL_SECONDS),
        ]);

        $tokens = $devices
            ->filter(fn (Device $d) => Rules::supportedDevice($d->app_version_code, $d->has_screen_lock, $minVersion))
            ->pluck('fcm_token')->values()->all();

        Log::info('login_approval.created', $context + ['approval_id' => $row->id, 'devices' => count($tokens)]);

        $ip = $input['ip'];
        \Illuminate\Support\defer(fn () => $this->afterCreate($row->id, $ip, $tokens, $context));

        return $decision + ['id' => $row->id, 'number' => $challenge['number']];
    }

    /**
     * Keycloak's GET. Null = 404 (unknown, cancelled, or approved and
     * already read once).
     */
    public function statusForKeycloak(string $id, string $requestId): ?string
    {
        $row = LoginApproval::find($id);
        if ($row === null) {
            return null;
        }
        $row = $this->expireIfDue($row, $requestId);

        if ($row->status === Rules::APPROVED && $row->consumed_at === null) {
            // One read only: whoever sets consumed_at first gets "approved".
            $claimed = LoginApproval::whereKey($id)->where('status', Rules::APPROVED)->whereNull('consumed_at')
                ->update(['consumed_at' => Carbon::now()]);
            if ($claimed === 1) {
                Log::info('login_approval.consumed', ['sub' => $row->sub, 'client_id' => $row->client_id, 'request_id' => $requestId, 'approval_id' => $id]);

                return Rules::APPROVED;
            }

            return null;
        }

        return Rules::keycloakStatus($row->status, $row->consumed_at !== null);
    }

    /**
     * Keycloak's DELETE ("Coba cara lain", sign-in abandoned). False = 404.
     * A finished request stays as it is; an approval nobody read yet is
     * made unreadable, since Keycloak no longer waits for it.
     */
    public function cancel(string $id, string $requestId): bool
    {
        $row = LoginApproval::find($id);
        if ($row === null) {
            return false;
        }
        $row = $this->expireIfDue($row, $requestId);
        $context = ['sub' => $row->sub, 'client_id' => $row->client_id, 'request_id' => $requestId, 'approval_id' => $id];

        if ($this->transition($id, Rules::CANCELLED, ['resolved_at' => Carbon::now()])) {
            Log::info('login_approval.cancelled', $context);
        } elseif ($row->status === Rules::APPROVED && $row->consumed_at === null) {
            LoginApproval::whereKey($id)->whereNull('consumed_at')->update(['consumed_at' => Carbon::now()]);
            Log::info('login_approval.cancelled', $context + ['after' => Rules::APPROVED]);
        }

        return true;
    }

    /**
     * Open requests of the caller for the app, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingFor(string $sub): array
    {
        $now = Carbon::now();
        $rows = LoginApproval::query()
            ->where('sub', $sub)
            ->where('created_at', '>=', $now->copy()->subSeconds(Rules::TTL_SECONDS + 60))
            ->where('status', Rules::PENDING)
            ->where('expires_at', '>', $now)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $apps = $this->catalogOf($rows->pluck('client_id')->unique()->values()->all());

        return $rows->map(fn (LoginApproval $r) => View::pendingItem([
            'id' => $r->id,
            'client_id' => $r->client_id,
            'browser' => $r->browser,
            'os' => $r->os,
            'ip_city' => $r->ip_city,
            'choices' => (array) $r->choices,
            'created_at' => $r->created_at->getTimestamp(),
            'expires_at' => $r->expires_at->getTimestamp(),
        ], $apps))->values()->all();
    }

    /**
     * The ASN's answer from the app. Only the owner's own request is found
     * (`sub` in the query, so another account's id is simply unknown).
     *
     * @return array{result: 'not_found'|'finished'|'answered', status: ?string, reason: ?string}
     */
    public function answer(string $sub, string $id, string $answer, ?int $number, string $requestId): array
    {
        $row = LoginApproval::whereKey($id)->where('sub', $sub)->first();
        if ($row === null) {
            return ['result' => 'not_found', 'status' => null, 'reason' => null];
        }
        $row = $this->expireIfDue($row, $requestId);
        if ($row->status !== Rules::PENDING) {
            return ['result' => 'finished', 'status' => $row->status, 'reason' => null];
        }

        $now = Carbon::now();
        $outcome = Rules::resolveAnswer($answer, (int) $row->number, $number);
        $startsPause = $outcome['status'] === Rules::DENIED
            && Rules::startsPause($this->recentOf($sub, $now)['denials'], $now->getTimestamp());

        $won = $this->transition($id, $outcome['status'], [
            'reason' => $outcome['reason'],
            'resolved_at' => $now,
            'started_pause' => $startsPause,
        ], true);
        if (! $won) {
            // Another phone answered first, or the clock ran out meanwhile.
            return ['result' => 'finished', 'status' => LoginApproval::whereKey($id)->value('status'), 'reason' => null];
        }

        $context = ['sub' => $sub, 'client_id' => $row->client_id, 'request_id' => $requestId, 'approval_id' => $id];

        if ($outcome['status'] === Rules::APPROVED) {
            Log::info('login_approval.approved', $context);

            return ['result' => 'answered', 'status' => Rules::APPROVED, 'reason' => null];
        }

        Log::warning('login_approval.denied', $context + ['reason' => $outcome['reason']]);
        $notice = View::deniedNotice((string) $outcome['reason'], $this->catalogOf([$row->client_id])[$row->client_id]['name'] ?? $row->client_id);
        $this->notifier->send($sub, Rules::TOPIC, $notice['title'], $notice['body'], $notice['data']);

        if ($startsPause) {
            Log::warning('login_approval.pause_started', $context + ['pause_seconds' => Rules::PAUSE_SECONDS]);
            $pause = View::pauseNotice();
            $this->notifier->send($sub, Rules::TOPIC, $pause['title'], $pause['body'], $pause['data']);
        }

        return ['result' => 'answered', 'status' => Rules::DENIED, 'reason' => $outcome['reason']];
    }

    /**
     * Push, then the place label, after Keycloak has its answer. The push
     * goes first so a slow geolocation provider (1 s timeout) never delays
     * it; the city fills the row when it arrives (the app reads it when the
     * ASN opens the request). Never throws: a missing place or a failed
     * push leaves the request usable.
     *
     * @param  list<string>  $tokens
     * @param  array<string, string>  $context
     */
    public function afterCreate(string $id, string $ip, array $tokens, array $context): void
    {
        $push = View::approvalPush($id);
        $this->notifier->pushToTokens($tokens, Rules::PUSH_TYPE, $push['title'], $push['body'], $push['data'], 'security');

        try {
            $label = $this->place->label($ip);
            if ($label !== null && $label !== '') {
                LoginApproval::whereKey($id)->update(['ip_city' => mb_substr($label, 0, 120)]);
            }
        } catch (\Throwable $e) {
            Log::warning('login_approval.place_failed', $context + ['approval_id' => $id, 'error' => $e::class]);
        }
    }

    /** Mark a pending request past its expiry as expired (once) and return the fresh row. */
    private function expireIfDue(LoginApproval $row, string $requestId): LoginApproval
    {
        $now = Carbon::now();
        if (Rules::effectiveStatus($row->status, $row->expires_at->getTimestamp(), $now->getTimestamp()) !== Rules::EXPIRED || $row->status === Rules::EXPIRED) {
            return $row;
        }

        $changed = LoginApproval::whereKey($row->id)->where('status', Rules::PENDING)->where('expires_at', '<=', $now)
            ->update(['status' => Rules::EXPIRED, 'resolved_at' => $row->expires_at]);
        if ($changed === 1) {
            Log::info('login_approval.expired', ['sub' => $row->sub, 'client_id' => $row->client_id, 'request_id' => $requestId, 'approval_id' => $row->id]);
        }

        return $row->fresh() ?? $row;
    }

    /**
     * pending -> $to, only if still pending (and, for an answer, not yet
     * expired). True when this call made the change.
     *
     * @param  array<string, mixed>  $extra
     */
    private function transition(string $id, string $to, array $extra, bool $mustBeLive = false): bool
    {
        if (! Rules::canTransition(Rules::PENDING, $to)) {
            return false;
        }

        return LoginApproval::whereKey($id)
            ->where('status', Rules::PENDING)
            ->when($mustBeLive, fn ($q) => $q->where('expires_at', '>', Carbon::now()))
            ->update(['status' => $to] + $extra) === 1;
    }

    /**
     * Denial times and creation times of the account's recent requests: the
     * longest look-back any rule needs is the pause window plus the pause.
     *
     * @return array{denials: list<int>, created: list<int>}
     */
    private function recentOf(string $sub, Carbon $now): array
    {
        $rows = LoginApproval::query()
            ->where('sub', $sub)
            ->where('created_at', '>=', $now->copy()->subSeconds(Rules::PAUSE_WINDOW_SECONDS + Rules::PAUSE_SECONDS + Rules::TTL_SECONDS))
            ->get(['status', 'resolved_at', 'created_at']);

        return [
            'denials' => $rows->filter(fn ($r) => $r->status === Rules::DENIED && $r->resolved_at !== null)
                ->map(fn ($r) => $r->resolved_at->getTimestamp())->values()->all(),
            'created' => $rows->map(fn ($r) => $r->created_at->getTimestamp())->values()->all(),
        ];
    }

    /**
     * Whether sign-in approval covers this account (FR-31, `/me`
     * `login_approval`): the same coverage rule create() applies, without
     * the per-sign-in device, pause and resend checks. Local reads only
     * (settings and Akses Layanan), no outbound call.
     */
    public function coversAccount(?string $nip, bool $reviewer): bool
    {
        return Rules::covers(
            $this->settings->loginApprovalMode(),
            $reviewer || $nip === KisaraAppIdentity::REVIEWER_NIP,
            fn () => $this->inPilot([$nip]),
        );
    }

    /** @param  list<?string>  $nips */
    private function inPilot(array $nips): bool
    {
        foreach (array_unique(array_filter($nips)) as $nip) {
            if ($nip !== KisaraAppIdentity::REVIEWER_NIP && $this->access->allows(Rules::PILOT_APP, $nip)['allowed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Name and launcher icon key per Keycloak client id, from the portal
     * app catalog. Missing clients are simply absent.
     *
     * @param  list<string>  $clientIds
     * @return array<string, array{name: ?string, icon: ?string}>
     */
    private function catalogOf(array $clientIds): array
    {
        try {
            return PortalApp::query()
                ->whereIn('keycloak_client_id', $clientIds)
                ->get(['keycloak_client_id', 'name', 'launcher_icon'])
                ->mapWithKeys(fn (PortalApp $a) => [(string) $a->keycloak_client_id => ['name' => $a->name, 'icon' => $a->launcher_icon]])
                ->all();
        } catch (\Throwable $e) {
            Log::warning('login_approval.catalog_failed', ['error' => $e::class]);

            return [];
        }
    }
}
