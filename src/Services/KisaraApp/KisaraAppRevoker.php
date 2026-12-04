<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Support\KisaraAppPushPayload;
use Nawasara\AsnPortal\Support\KisaraAppRevokeSelection;
use Psr\Log\LoggerInterface;

/**
 * Marks Kisara Mobile devices revoked when their Keycloak session ends, and
 * tells each phone with a data-only `session.revoked` push so the app signs
 * out at once instead of waiting for its next refresh (at most one access
 * token lifetime).
 *
 * The push goes to the selected tokens directly and BEFORE `revoked_at` is
 * set. A push failure never fails the revoke: it is logged and the rows are
 * still marked. Logs carry the sub and a count, never tokens.
 */
class KisaraAppRevoker
{
    public const TYPE = 'session.revoked';

    public function __construct(private readonly PushSender $sender)
    {
    }

    /** DELETE one session: the devices signed in with these Keycloak session ids. */
    public function revokeSessions(string $sub, array $sessionIds): int
    {
        return $this->revoke($sub, fn (array $rows) => KisaraAppRevokeSelection::bySessions($rows, $sessionIds));
    }

    /** Logout-others: every device of the account except the caller's own session. */
    public function revokeOthers(string $sub, ?string $currentSessionId): int
    {
        return $this->revoke($sub, fn (array $rows) => KisaraAppRevokeSelection::exceptSession($rows, $currentSessionId));
    }

    /** Account disabled or similar: every device of the account. */
    public function revokeAll(string $sub): int
    {
        return $this->revoke($sub, fn (array $rows) => KisaraAppRevokeSelection::exceptSession($rows, null));
    }

    /** @param callable(list<array<string, mixed>>): list<array<string, mixed>> $select */
    private function revoke(string $sub, callable $select): int
    {
        try {
            $rows = Device::query()->where('sub', $sub)->whereNull('revoked_at')
                ->get(['id', 'fcm_token', 'keycloak_session_id', 'revoked_at'])
                ->makeVisible('fcm_token')
                ->map(fn (Device $d) => $d->only(['id', 'fcm_token', 'keycloak_session_id', 'revoked_at']))
                ->all();

            return self::apply(
                $this->sender,
                Log::channel(),
                $sub,
                $select($rows),
                fn (array $ids) => Device::whereIn('id', $ids)->update(['revoked_at' => now()]),
                fn (string $token) => Device::where('fcm_token', $token)->delete(),
            );
        } catch (\Throwable $e) {
            // The session is already ended at Keycloak; a failure here must not undo that.
            Log::error('kisara_app.device.revoke_failed', ['error' => $e::class]);

            return 0;
        }
    }

    /**
     * Push first, then mark. Neither step can stop the other.
     *
     * @param  list<array<string, mixed>>  $selected
     * @param  callable(list<int>): void  $markRevoked
     * @param  callable(string): void  $forgetToken
     */
    public static function apply(PushSender $sender, LoggerInterface $log, string $sub, array $selected, callable $markRevoked, callable $forgetToken): int
    {
        if ($selected === []) {
            return 0;
        }

        try {
            PushBatch::run(
                $sender,
                $log,
                'data',
                array_values(array_map(fn (array $d) => (string) $d['fcm_token'], $selected)),
                null,
                null,
                KisaraAppPushPayload::dataOnly(self::TYPE, []),
                null,
                $forgetToken,
            );
        } catch (\Throwable $e) {
            $log->warning('kisara_app.device.revoke_push_failed', ['error' => $e::class]);
        }

        $markRevoked(array_values(array_map(fn (array $d) => (int) $d['id'], $selected)));
        $log->info('device.revoked', ['sub' => $sub, 'count' => count($selected)]);

        return count($selected);
    }
}
