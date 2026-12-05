<?php

namespace Nawasara\AsnPortal\Support;

use Nawasara\AsnPortal\Services\KisaraApp\ModuleAccess;

/**
 * Pure rules for the admin-editable Kisara app settings (FR-20): what is
 * valid, and which source (database or config) each effective value has.
 */
final class KisaraAppSettingsRules
{
    public const MIN_VERSION = 'min_version_code';

    public const RECOMMENDED_VERSION = 'recommended_version_code';

    public const SUPPORT_URL = 'support_url';

    public const KEYS = [self::MIN_VERSION, self::RECOMMENDED_VERSION, self::SUPPORT_URL];

    public const REASON_MAX = 200;

    public const SOURCE_DATABASE = 'database';

    public const SOURCE_CONFIG = 'config';

    /** Android version codes are signed 32-bit integers. */
    private const VERSION_MAX = 2147483647;

    /**
     * @param  array<string, mixed>  $input  keyed by KEYS
     * @return array<string, string> field => Indonesian message; empty when valid
     */
    public static function validate(array $input, ?string $reason): array
    {
        $errors = [];

        $min = self::parseVersion($input[self::MIN_VERSION] ?? null);
        $recommended = self::parseVersion($input[self::RECOMMENDED_VERSION] ?? null);

        if ($min === null) {
            $errors[self::MIN_VERSION] = 'Versi minimum harus bilangan bulat 0 atau lebih.';
        }
        if ($recommended === null) {
            $errors[self::RECOMMENDED_VERSION] = 'Versi yang disarankan harus bilangan bulat 0 atau lebih.';
        }
        if ($min !== null && $recommended !== null && $recommended > 0 && $recommended < $min) {
            $errors[self::RECOMMENDED_VERSION] = 'Versi yang disarankan tidak boleh lebih rendah dari versi minimum.';
        }

        if (! self::isHttpsUrl($input[self::SUPPORT_URL] ?? null)) {
            $errors[self::SUPPORT_URL] = 'Tautan bantuan harus alamat https yang valid.';
        }

        $reason = trim((string) $reason);
        if ($reason === '') {
            $errors['reason'] = 'Alasan wajib diisi.';
        } elseif (mb_strlen($reason) > self::REASON_MAX) {
            $errors['reason'] = 'Alasan paling banyak '.self::REASON_MAX.' karakter.';
        }

        return $errors;
    }

    /** A non-negative integer from a form string or int, else null. 0 means "no limit". */
    public static function parseVersion(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 && $value <= self::VERSION_MAX ? $value : null;
        }
        if (! is_string($value) || ! preg_match('/^\d{1,10}$/', trim($value))) {
            return null;
        }
        $int = (int) trim($value);

        return $int <= self::VERSION_MAX ? $int : null;
    }

    /** Absolute https URL with a host, no credentials in it, no spaces. */
    public static function isHttpsUrl(mixed $value): bool
    {
        if (! is_string($value) || $value !== trim($value) || mb_strlen($value) > 255) {
            return false;
        }
        $parts = parse_url($value);

        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && ! isset($parts['user'], $parts['pass'])
            && ! preg_match('/\s/', $value);
    }

    /** True when the new minimum locks out versions that could run before. */
    public static function raisesMinimum(int $old, int $new): bool
    {
        return $new > $old;
    }

    /**
     * Database first, then config. A stored row that no longer passes the
     * rules (edited by hand) is ignored, so a bad row cannot break /me.
     *
     * @param  array<string, string|null>  $stored  rows of the settings table
     * @param  array<string, mixed>  $config  config('nawasara-asn-portal.kisara_app')
     * @return array<string, array{value: int|string, source: string}>
     */
    public static function resolve(array $stored, array $config): array
    {
        $out = [];

        foreach ([self::MIN_VERSION, self::RECOMMENDED_VERSION] as $key) {
            $fromDb = array_key_exists($key, $stored) ? self::parseVersion($stored[$key]) : null;
            $out[$key] = $fromDb !== null
                ? ['value' => $fromDb, 'source' => self::SOURCE_DATABASE]
                : ['value' => ModuleAccess::versionCode($config[$key] ?? 0), 'source' => self::SOURCE_CONFIG];
        }

        $url = $stored[self::SUPPORT_URL] ?? null;
        $out[self::SUPPORT_URL] = self::isHttpsUrl($url)
            ? ['value' => $url, 'source' => self::SOURCE_DATABASE]
            : ['value' => (string) ($config[self::SUPPORT_URL] ?? ''), 'source' => self::SOURCE_CONFIG];

        return $out;
    }
}
