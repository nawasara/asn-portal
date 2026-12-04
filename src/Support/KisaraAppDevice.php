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

    public const PLATFORMS = ['android', 'ios'];

    public const TOKEN_MIN = 32;

    public const TOKEN_MAX = 255;

    public const LABEL_MAX = 60;

    /** Newest devices kept per account; a forgotten phone must not crowd out the one in use. */
    public const MAX_PER_SUB = 10;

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
     * What a registration did, from the sub that held the token before (null
     * when the token is new) and the sub registering it now.
     */
    public static function outcome(?string $previousSub, string $sub): string
    {
        if ($previousSub === null) {
            return self::CREATED;
        }

        return $previousSub === $sub ? self::REFRESHED : self::MOVED;
    }

    /** Last 8 characters, the only part of a token that may appear in a log line. */
    public static function mask(?string $token): string
    {
        return $token === null ? '' : substr($token, -8);
    }
}
