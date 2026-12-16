<?php

namespace Nawasara\AsnPortal\Support;

/**
 * The per-account limit on /kisara-app/* (limiter `nawasara-kisara-app`).
 * NFR-S02: 60 requests per minute per `sub`, changeable with
 * KISARA_APP_RATE_PER_MINUTE. A request without a verified `sub` (rejected
 * further on anyway) is counted per IP.
 */
final class KisaraAppRateLimit
{
    public const DEFAULT_PER_MINUTE = 60;

    /** Configured value when it is a positive integer, else DEFAULT_PER_MINUTE. */
    public static function perMinute(mixed $configured): int
    {
        $value = is_numeric($configured) ? (int) $configured : 0;

        return $value > 0 ? $value : self::DEFAULT_PER_MINUTE;
    }

    /** Configured hourly value when it is a positive integer, else $default. */
    public static function perHourOr(mixed $configured, int $default): int
    {
        $value = is_numeric($configured) ? (int) $configured : 0;

        return $value > 0 ? $value : $default;
    }

    public static function key(?string $sub, string $ip): string
    {
        return $sub !== null && $sub !== '' ? 'kisara-app:'.$sub : 'kisara-app-ip:'.$ip;
    }
}
