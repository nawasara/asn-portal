<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * How many document verifications may run at once, app and admin together
 * (review B2). Each one holds a PHP worker and the Esign Client for up to
 * 90 s, so without a cap a handful of large PDFs can starve the pool.
 *
 * A slot is a named cache lock; acquire() tries slot 1..n in turn and keeps
 * the first that is free. None free: the caller answers 503 `tte_busy`
 * straight away instead of queueing.
 */
final class TteVerifySlots
{
    public const DEFAULT_SLOTS = 3;

    public const MAX_SLOTS = 20;

    /** Configured value when it is a positive integer (at most MAX_SLOTS), else DEFAULT_SLOTS. */
    public static function count(mixed $configured): int
    {
        $value = is_numeric($configured) ? (int) $configured : 0;

        return $value > 0 ? min($value, self::MAX_SLOTS) : self::DEFAULT_SLOTS;
    }

    public static function key(int $slot): string
    {
        return 'nawasara-asn-portal:tte-verify-slot-'.$slot;
    }

    /**
     * @template T
     *
     * @param  callable(int): (T|null)  $tryAcquire  the held lock, or null when that slot is taken
     * @return T|null
     */
    public static function acquire(int $slots, callable $tryAcquire): mixed
    {
        for ($slot = 1; $slot <= $slots; $slot++) {
            $held = $tryAcquire($slot);
            if ($held !== null) {
                return $held;
            }
        }

        return null;
    }
}
