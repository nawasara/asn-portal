<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Pure rules for the "coming soon" teasers of the Kisara mobile app (FR-26,
 * D-13): when /me shows one, its JSON shape, and the keyed hash that log
 * lines carry instead of the raw `sub`.
 */
final class KisaraAppTeasers
{
    public const ATTENDANCE_MODULE = 'attendance';

    /** Hex characters of the log hash: enough to correlate, too short to be a lookup key. */
    private const HASH_LENGTH = 16;

    /**
     * The attendance teaser shows while the admin switch is on and the
     * attendance module is not open for this ASN (missing or disabled).
     *
     * @param  list<array{key: string, enabled: bool, stage: ?int}>  $modules  ModuleAccess::forNip()
     */
    public static function attendanceVisible(bool $switchOn, array $modules): bool
    {
        if (! $switchOn) {
            return false;
        }

        foreach ($modules as $module) {
            if (($module['key'] ?? null) === self::ATTENDANCE_MODULE && ($module['enabled'] ?? false) === true) {
                return false;
            }
        }

        return true;
    }

    /**
     * `teasers` of /me: `{"attendance": {"interested": bool}}` when the
     * teaser shows, otherwise `{}`. Always an object, so an empty value
     * encodes as `{}` and never as `[]` or null.
     *
     * @param  ?bool  $attendanceInterested  null when the teaser does not show
     */
    public static function present(?bool $attendanceInterested): \stdClass
    {
        $teasers = new \stdClass;
        if ($attendanceInterested !== null) {
            $teasers->attendance = ['interested' => $attendanceInterested];
        }

        return $teasers;
    }

    /** HMAC of the sub with an app secret, truncated: correlates log lines without exposing the account. */
    public static function subHash(string $sub, string $secret): string
    {
        return substr(hash_hmac('sha256', $sub, $secret), 0, self::HASH_LENGTH);
    }
}
