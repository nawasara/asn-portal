<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Pure rules behind POST/DELETE /kisara-app/devices.
 *
 * The token check mirrors the citizen app's device endpoint
 * (nawasara/citizen DeviceController) so both apps accept the same FCM
 * shapes. It is copied on purpose: this package must not depend on citizen.
 * The upper bound is 255, not 512, because the column is varchar(255).
 */
final class KisaraAppDevice
{
    public const CREATED = 'created';

    public const REFRESHED = 'refreshed';

    public const MOVED = 'moved';

    /** Same token as a revoked row, same Keycloak session or none: the row stays revoked (SR-07). */
    public const REVOKED = 'revoked';

    public const PLATFORMS = ['android', 'ios'];

    public const TOKEN_MIN = 32;

    public const TOKEN_MAX = 255;

    public const LABEL_MAX = 60;

    /** Newest devices kept per account; a forgotten phone must not crowd out the one in use. */
    public const MAX_PER_SUB = 10;

    /**
     * A device not seen (no app open, so no re-registration) for this many
     * days is deleted by the daily prune. Above the app's 30-day offline
     * idle limit, so a phone still allowed to show the app is never cut.
     */
    public const STALE_AFTER_DAYS = 35;

    /** Floor for a configured value: never at or below the 30-day offline idle. */
    public const STALE_MIN_DAYS = 31;

    /** FCM tokens are URL-safe: letters, digits, underscore, hyphen, colon. `D` stops a trailing newline matching `$`. */
    public const SESSION_ID_PATTERN = '/^[A-Za-z0-9._\-]{1,64}$/D';

    public const TOKEN_PATTERN = '/^[A-Za-z0-9_\-:]+$/D';

    public static function isValidToken(mixed $token): bool
    {
        return is_string($token)
            && strlen($token) >= self::TOKEN_MIN
            && strlen($token) <= self::TOKEN_MAX
            && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * Free-text device name: control characters turned into spaces, spaces collapsed, trimmed, null when
     * nothing is left. Length is validated by the caller (LABEL_MAX), not cut
     * here, so an oversized label is rejected rather than silently shortened.
     */
    public static function cleanLabel(mixed $label): ?string
    {
        if (! is_string($label)) {
            return null;
        }

        // A control character (tab, newline) may be the only thing between two
        // words, so it becomes a space; runs of spaces then collapse to one.
        $clean = preg_replace('/[\p{Cc}\s]+/u', ' ', $label);
        $clean = trim($clean ?? '');

        return $clean === '' ? null : $clean;
    }

    /**
     * The Keycloak session id (`sid` claim) a device registered under. Null
     * unless it is a non-empty string of at most 64 characters from
     * [A-Za-z0-9._-]: a malformed claim must not reach the column.
     */
    public static function cleanSessionId(mixed $sid): ?string
    {
        return is_string($sid) && preg_match(self::SESSION_ID_PATTERN, $sid) === 1 ? $sid : null;
    }

    /**
     * What a registration does, from the row that held the token before
     * (sub null when the token is new; whether it was revoked and under which
     * Keycloak session) and the sub and session registering it now. A token
     * held by another sub moves to the caller: the token is unique, so it is
     * never active for two accounts.
     */
    public static function outcome(?string $previousSub, string $sub, bool $previousRevoked = false, ?string $previousSessionId = null, ?string $sessionId = null): string
    {
        if ($previousSub === null) {
            return self::CREATED;
        }

        if ($previousSub !== $sub) {
            return self::MOVED;
        }

        // A revoked session's access token lives up to 5 minutes; it must not
        // bring the device back. Only a new sign-in, proven by a session id
        // different from the revoked row's, does. Without a session id the
        // caller cannot prove that, so the row stays revoked (fail closed).
        if ($previousRevoked && ($sessionId === null || $sessionId === $previousSessionId)) {
            return self::REVOKED;
        }

        return self::REFRESHED;
    }

    /** Configured stale window, STALE_AFTER_DAYS when unset or invalid, never below STALE_MIN_DAYS. */
    public static function staleDays(mixed $configured): int
    {
        $days = is_numeric($configured) ? (int) $configured : 0;

        return $days > 0 ? max(self::STALE_MIN_DAYS, $days) : self::STALE_AFTER_DAYS;
    }

    /**
     * The `has_screen_lock` flag of POST /devices: true/false from a JSON
     * bool, 1/0 or the strings "true"/"false"/"1"/"0"; null when missing or
     * anything else. Never a PHP cast: (bool) "false" is true.
     */
    public static function screenLock(mixed $value): ?bool
    {
        if ($value === null || $value === '' || ! is_scalar($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /** Last 8 characters, the only part of a token that may appear in a log line. */
    public static function mask(?string $token): string
    {
        return $token === null ? '' : substr($token, -8);
    }
}
