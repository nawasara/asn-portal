<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Small readers for BSrE response values. The Esign Client returns missing
 * text as the literal string "null", status codes as a string or an int
 * depending on the status, and dates as ISO-8601 with milliseconds.
 */
final class TteValues
{
    /** Trimmed text, or null for missing, empty and the literal "null". */
    public static function text(mixed $value, int $max = 500): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strcasecmp($value, 'null') === 0) {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    /**
     * An upper-case code (VALID, NO_SIGNATURE, ISSUE, ...) or UNKNOWN. Only
     * code-shaped values pass, so nothing odd reaches the app or a log.
     */
    public static function code(mixed $value): string
    {
        $value = is_string($value) ? strtoupper(trim($value)) : '';

        return preg_match('/^[A-Z][A-Z0-9_]{0,39}$/', $value) === 1 ? $value : 'UNKNOWN';
    }

    /** UTC instant, or null when missing or unparsable. */
    public static function date(mixed $value): ?\DateTimeImmutable
    {
        $text = self::text($value, 64);
        if ($text === null || preg_match('/^\d{4}-\d{2}-\d{2}T/', $text) !== 1) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($text))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    public static function iso(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    /** True only for a real boolean true: a missing flag never reads as valid. */
    public static function flag(mixed $value): bool
    {
        return $value === true;
    }
}
