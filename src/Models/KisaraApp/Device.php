<?php

namespace Nawasara\AsnPortal\Models\KisaraApp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Nawasara\AsnPortal\Support\KisaraAppDevice;

/**
 * A phone registered for Kisara Mobile push. See the migration for why the
 * token is unique across accounts. The token is a credential for sending
 * pushes: never serialize it into an API response or a log line.
 */
class Device extends Model
{
    protected $table = 'nawasara_kisara_app_devices';

    protected $fillable = ['sub', 'nip', 'fcm_token', 'platform', 'app_version_code', 'has_screen_lock', 'device_label', 'keycloak_session_id', 'last_seen_at', 'revoked_at'];

    protected $hidden = ['fcm_token'];

    protected $casts = [
        'app_version_code' => 'integer',
        'has_screen_lock' => 'boolean',
        'last_seen_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * Register or refresh a token for an account.
     *
     * Moves the row when another account held the token (the phone changed
     * hands; the token is unique, so it is never active for two accounts),
     * clears `revoked_at` on a fresh sign-in, overwrites `keycloak_session_id`
     * with the current token's `sid`, and trims the account's oldest devices
     * beyond MAX_PER_SUB. A row revoked under the same `sid`, or re-registered
     * by a token without one (session ended
     * by the person or an admin, access token not yet expired) is left
     * revoked and untouched: outcome REVOKED. The row is locked while decided so
     * two concurrent registrations of one token cannot both claim "created".
     *
     * @return array{device: self, outcome: string}
     */
    public static function register(string $sub, string $nip, string $token, string $platform, ?int $appVersionCode, ?string $label, ?string $sessionId = null, ?bool $hasScreenLock = null): array
    {
        try {
            return DB::transaction(fn () => self::registerLocked($sub, $nip, $token, $platform, $appVersionCode, $label, $sessionId, $hasScreenLock));
        } catch (UniqueConstraintViolationException) {
            // Lost the race on the unique token: the row exists now, so the retry updates it.
            return DB::transaction(fn () => self::registerLocked($sub, $nip, $token, $platform, $appVersionCode, $label, $sessionId, $hasScreenLock));
        }
    }

    private static function registerLocked(string $sub, string $nip, string $token, string $platform, ?int $appVersionCode, ?string $label, ?string $sessionId = null, ?bool $hasScreenLock = null): array
    {
        $device = self::where('fcm_token', $token)->lockForUpdate()->first() ?? new self(['fcm_token' => $token]);
        $outcome = KisaraAppDevice::outcome(
            $device->exists ? $device->sub : null,
            $sub,
            $device->exists && $device->revoked_at !== null,
            $device->exists ? $device->keycloak_session_id : null,
            $sessionId,
        );

        if ($outcome === KisaraAppDevice::REVOKED) {
            // Revoked with this very session: leave the row as it is.
            return ['device' => $device, 'outcome' => $outcome];
        }

        $device->fill([
            'sub' => $sub,
            'nip' => $nip,
            'platform' => $platform,
            'app_version_code' => $appVersionCode,
            // Null when the app did not say (builds before FR-27): counts as no lock.
            'has_screen_lock' => $hasScreenLock,
            'device_label' => $label,
            'last_seen_at' => now(),
            'keycloak_session_id' => $sessionId,
            'revoked_at' => null,
        ]);

        $device->save();

        $keep = self::where('sub', $sub)
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->limit(KisaraAppDevice::MAX_PER_SUB)
            ->pluck('id');
        self::where('sub', $sub)->whereNotIn('id', $keep)->delete();

        return ['device' => $device, 'outcome' => $outcome];
    }
}
