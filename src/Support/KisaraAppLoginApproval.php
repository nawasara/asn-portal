<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Pure rules of sign-in approval in the Kisara app (FR-27, D-16, NFR-S13):
 * the number and its decoys, the state machine, the push-bombing pause, the
 * resend limit and who is offered the approval. No framework, so every rule
 * is tested without a database. LoginApprovals does the I/O around them.
 *
 * Times are unix seconds.
 */
final class KisaraAppLoginApproval
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DENIED = 'denied';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::PENDING, self::APPROVED, self::DENIED, self::EXPIRED, self::CANCELLED];

    /** Denial reasons. */
    public const NOT_ME = 'not_me';

    public const WRONG_NUMBER = 'wrong_number';

    public const ANSWER_APPROVE = 'approve';

    public const ANSWER_NOT_ME = 'not_me';

    public const ANSWERS = [self::ANSWER_APPROVE, self::ANSWER_NOT_ME];

    /** Life of a request (FSD §10). */
    public const TTL_SECONDS = 120;

    /** D-16: this many denials (not_me or wrong number) within the window pause the account. */
    public const PAUSE_DENIALS = 3;

    public const PAUSE_WINDOW_SECONDS = 3600;

    public const PAUSE_SECONDS = 3600;

    /** "Kirim ulang": at most this many requests per window per account. */
    public const RESEND_MAX = 3;

    public const RESEND_WINDOW_SECONDS = 600;

    /** Rows older than this are deleted; equals the admin stats window, so no aggregate table is needed. */
    public const RETENTION_DAYS = 30;

    /** Admin switch modes (setting `login_approval`). */
    public const MODE_OFF = 'off';

    public const MODE_PILOT = 'pilot';

    public const MODE_ALL = 'all';

    /** Akses Layanan app key of the pilot group. */
    public const PILOT_APP = 'kisara-app-login-approval';

    /** Inbox topic of the security notices (denied, pause started). */
    public const TOPIC = 'security.login_approval';

    /** Push `type` of a new request. */
    public const PUSH_TYPE = 'login.approval';

    /**
     * Default minimum app version code: no build reaches it, so nobody is
     * offered the approval until KISARA_APP_LOGIN_APPROVAL_MIN_VERSION_CODE
     * names the first release that can answer (fail closed).
     */
    public const MIN_VERSION_PLACEHOLDER = 2147483647;

    /**
     * Keycloak calls per minute per API token: one POST per sign-in that
     * passes the password step plus a status poll every 2 s while it waits.
     * Sized for the morning peak with every ASN on (FR-27, mode `all`).
     */
    public const RATE_LIMIT_PER_MINUTE = 6000;

    /** The only scope a Keycloak token for these routes may carry (NFR-S12). */
    public const SCOPE = 'asn-portal.login-approval';

    public const NUMBER_MIN = 10;

    public const NUMBER_MAX = 99;

    /**
     * The number shown in the browser and the three choices the app shows
     * (the number and two distinct decoys, in random order). Every draw uses
     * the CSPRNG; `$randomInt` exists only so a test can feed a fixed source.
     *
     * @param  (callable(int, int): int)|null  $randomInt
     * @return array{number: int, choices: list<int>}
     */
    public static function challenge(?callable $randomInt = null): array
    {
        $draw = $randomInt ?? static fn (int $min, int $max): int => random_int($min, $max);

        $number = $draw(self::NUMBER_MIN, self::NUMBER_MAX);
        $choices = [$number];
        $guard = 0;
        while (count($choices) < 3) {
            $decoy = $draw(self::NUMBER_MIN, self::NUMBER_MAX);
            if (! in_array($decoy, $choices, true)) {
                $choices[] = $decoy;
            } elseif (++$guard > 1000) {
                // A broken source: fall back to the next free numbers, still distinct.
                for ($n = self::NUMBER_MIN; count($choices) < 3; $n++) {
                    if (! in_array($n, $choices, true)) {
                        $choices[] = $n;
                    }
                }
            }
        }

        // Fisher-Yates with the same source, so the right answer has no fixed place.
        for ($i = count($choices) - 1; $i > 0; $i--) {
            $j = $draw(0, $i);
            [$choices[$i], $choices[$j]] = [$choices[$j], $choices[$i]];
        }

        return ['number' => $number, 'choices' => $choices];
    }

    /** Only pending moves, and only to a final state. Finished requests never change (FSD §5). */
    public static function canTransition(string $from, string $to): bool
    {
        return $from === self::PENDING && in_array($to, [self::APPROVED, self::DENIED, self::EXPIRED, self::CANCELLED], true);
    }

    /** A pending request past its expiry is expired, whether or not the row says so yet. */
    public static function effectiveStatus(string $status, int $expiresAt, int $now): string
    {
        return $status === self::PENDING && $now >= $expiresAt ? self::EXPIRED : $status;
    }

    /**
     * Outcome of the ASN's answer to a pending request. A wrong number is a
     * denial (no second guess, D-16).
     *
     * @return array{status: string, reason: ?string}
     */
    public static function resolveAnswer(string $answer, int $number, ?int $chosen): array
    {
        if ($answer === self::ANSWER_APPROVE && $chosen === $number) {
            return ['status' => self::APPROVED, 'reason' => null];
        }

        return ['status' => self::DENIED, 'reason' => $answer === self::ANSWER_APPROVE ? self::WRONG_NUMBER : self::NOT_ME];
    }

    /**
     * Start times of every pause the denials cause: a denial that is the
     * PAUSE_DENIALS-th within PAUSE_WINDOW_SECONDS starts a pause of
     * PAUSE_SECONDS. Denials during a pause (late answers to older requests)
     * neither extend it nor count towards the next one.
     *
     * @param  list<int>  $denials
     * @return list<int>
     */
    public static function pauseStarts(array $denials): array
    {
        sort($denials);
        $starts = [];
        $pauseEnd = null;
        $counted = [];

        foreach ($denials as $at) {
            if ($pauseEnd !== null && $at < $pauseEnd) {
                continue;
            }
            $counted = array_values(array_filter($counted, fn (int $t) => $t > $at - self::PAUSE_WINDOW_SECONDS));
            $counted[] = $at;
            if (count($counted) >= self::PAUSE_DENIALS) {
                $starts[] = $at;
                $pauseEnd = $at + self::PAUSE_SECONDS;
                $counted = [];
            }
        }

        return $starts;
    }

    /**
     * End of the pause in force at `$now`, or null when not paused.
     *
     * @param  list<int>  $denials  times of denials, any order
     */
    public static function pausedUntil(array $denials, int $now): ?int
    {
        $starts = self::pauseStarts($denials);
        if ($starts === []) {
            return null;
        }
        $until = max($starts) + self::PAUSE_SECONDS;

        return $until > $now ? $until : null;
    }

    /**
     * Whether a denial at `$at` starts a pause (one notice per pause).
     *
     * @param  list<int>  $earlierDenials
     */
    public static function startsPause(array $earlierDenials, int $at): bool
    {
        return count(self::pauseStarts([...$earlierDenials, $at])) > count(self::pauseStarts($earlierDenials));
    }

    /** @param  list<int>  $createdAt  creation times of the account's recent requests */
    public static function canCreate(array $createdAt, int $now): bool
    {
        return count(self::inResendWindow($createdAt, $now)) < self::RESEND_MAX;
    }

    /**
     * Seconds until one more request is allowed.
     *
     * @param  list<int>  $createdAt
     */
    public static function resendRetryAfter(array $createdAt, int $now): int
    {
        $recent = self::inResendWindow($createdAt, $now);
        if (count($recent) < self::RESEND_MAX) {
            return 0;
        }
        rsort($recent);
        // The request that must leave the window for a slot to free up.
        $blocking = $recent[self::RESEND_MAX - 1];

        return max(1, $blocking + self::RESEND_WINDOW_SECONDS - $now);
    }

    public static function supportedDevice(?int $versionCode, ?bool $hasScreenLock, int $minVersion): bool
    {
        return $versionCode !== null && $versionCode >= $minVersion && $hasScreenLock === true;
    }

    /** Minimum app version code from config/env; missing, zero or invalid means the placeholder. */
    public static function minVersion(mixed $configured): int
    {
        if (is_int($configured) || (is_string($configured) && preg_match('/^\d{1,10}$/', $configured) === 1)) {
            $value = (int) $configured;

            return $value > 0 && $value <= self::MIN_VERSION_PLACEHOLDER ? $value : self::MIN_VERSION_PLACEHOLDER;
        }

        return self::MIN_VERSION_PLACEHOLDER;
    }

    /**
     * Why the feature does not cover this account, or null when it does:
     * the switch is off (any unknown mode counts as off), the account is the
     * store reviewer, or pilot mode and the ASN is not in the pilot group.
     * Pilot membership is only looked up in pilot mode. Devices are not part
     * of coverage: decide() checks them per sign-in.
     *
     * @param  callable(): bool  $inPilot
     * @return 'switch_off'|'reviewer'|'not_in_pilot'|null
     */
    public static function coverageSkip(string $mode, bool $reviewer, callable $inPilot): ?string
    {
        if ($mode !== self::MODE_ALL && $mode !== self::MODE_PILOT) {
            return 'switch_off';
        }
        if ($reviewer) {
            return 'reviewer';
        }
        if ($mode === self::MODE_PILOT && ! $inPilot()) {
            return 'not_in_pilot';
        }

        return null;
    }

    /**
     * Whether sign-in approval covers this account (FR-31, `/me`
     * `login_approval`). Same rule as the first checks of decide().
     *
     * @param  callable(): bool  $inPilot
     */
    public static function covers(string $mode, bool $reviewer, callable $inPilot): bool
    {
        return self::coverageSkip($mode, $reviewer, $inPilot) === null;
    }

    /**
     * Who is offered the approval when Keycloak asks. Checked in this order
     * so the cheap and decisive reasons come first; pilot membership is only
     * looked up in pilot mode.
     *
     *   offer      create the request and push it
     *   skipped    not for this ASN: Keycloak shows OTP (204)
     *   throttled  paused or too many requests: Keycloak shows OTP (429)
     *
     * @param  array{mode: string, in_pilot: callable(): bool, reviewer: bool, devices: list<array{app_version_code: ?int, has_screen_lock: ?bool}>, min_version: int, denials: list<int>, created: list<int>, now: int}  $ctx
     * @return array{outcome: 'offer'|'skipped'|'throttled', reason: ?string, retry_after: ?int}
     */
    public static function decide(array $ctx): array
    {
        $skip = fn (string $reason) => ['outcome' => 'skipped', 'reason' => $reason, 'retry_after' => null];

        $notCovered = self::coverageSkip($ctx['mode'], $ctx['reviewer'], $ctx['in_pilot']);
        if ($notCovered !== null) {
            return $skip($notCovered);
        }

        $devices = $ctx['devices'];
        if ($devices === []) {
            return $skip('no_device');
        }
        $current = array_filter($devices, fn (array $d) => $d['app_version_code'] !== null && $d['app_version_code'] >= $ctx['min_version']);
        if ($current === []) {
            return $skip('unsupported_version');
        }
        if (array_filter($current, fn (array $d) => $d['has_screen_lock'] === true) === []) {
            return $skip('no_screen_lock');
        }

        $pausedUntil = self::pausedUntil($ctx['denials'], $ctx['now']);
        if ($pausedUntil !== null) {
            return ['outcome' => 'throttled', 'reason' => 'paused', 'retry_after' => $pausedUntil - $ctx['now']];
        }
        if (! self::canCreate($ctx['created'], $ctx['now'])) {
            return ['outcome' => 'throttled', 'reason' => 'resend_limit', 'retry_after' => self::resendRetryAfter($ctx['created'], $ctx['now'])];
        }

        return ['outcome' => 'offer', 'reason' => null, 'retry_after' => null];
    }

    /**
     * What GET /login-approval/challenges/{id} tells Keycloak, or null for
     * 404. Approved is told once: after Keycloak has read it, the request is
     * finished and reads as unknown. Cancelled was Keycloak's own doing.
     */
    public static function keycloakStatus(string $status, bool $consumed): ?string
    {
        return match ($status) {
            self::APPROVED => $consumed ? null : self::APPROVED,
            self::PENDING, self::DENIED, self::EXPIRED => $status,
            default => null,
        };
    }

    /**
     * Limiter key of the Keycloak routes: the API token, so one Keycloak
     * cluster behind several addresses is one caller. The IP only when no
     * token is known (never, behind api.auth).
     */
    public static function rateLimitKey(?int $tokenId, string $ip): string
    {
        return $tokenId !== null ? 'login-approval:token:'.$tokenId : 'login-approval:ip:'.$ip;
    }

    /** Configured calls per minute, RATE_LIMIT_PER_MINUTE when unset or not positive. */
    public static function rateLimitPerMinute(mixed $configured): int
    {
        $value = is_numeric($configured) ? (int) $configured : 0;

        return $value > 0 ? $value : self::RATE_LIMIT_PER_MINUTE;
    }

    /**
     * NFR-S12: the token reaching /login-approval/* is Keycloak's own: it
     * has an IP allow-list (checked by api.auth) and carries this scope and
     * nothing else, so a leaked general token can never create or read
     * sign-in approvals.
     *
     * @param  array<int, mixed>|null  $allowedIps
     * @param  list<string>  $scopes
     */
    public static function dedicatedToken(?array $allowedIps, array $scopes): bool
    {
        $ips = array_filter((array) $allowedIps, fn ($ip) => is_string($ip) && trim($ip) !== '');

        return $ips !== [] && array_values(array_unique($scopes)) === [self::SCOPE];
    }

    /**
     * @param  list<int>  $createdAt
     * @return list<int>
     */
    private static function inResendWindow(array $createdAt, int $now): array
    {
        return array_values(array_filter($createdAt, fn (int $t) => $t > $now - self::RESEND_WINDOW_SECONDS));
    }
}
