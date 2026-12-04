<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Nawasara\AsnPortal\Services\KisaraAccess;

/**
 * Which Kisara mobile modules are open for one ASN (FR-18).
 *
 * A module is an entry of config `access.apps` whose key starts with
 * `kisara-app-` (e.g. `kisara-app-attendance`), so the admin manages it on the
 * same page "Akses Layanan Kisara" as every other app. The decision itself
 * is KisaraAccess::allows(): kill switch, open to all, per-NIP row. The
 * app sees the key without the prefix (`attendance`).
 */
class ModuleAccess
{
    public const APP_PREFIX = 'kisara-app-';

    public function __construct(private readonly KisaraAccess $access) {}

    /**
     * @return list<array{key: string, enabled: bool, stage: ?int}>
     */
    public function forNip(string $nip): array
    {
        $decisions = [];
        foreach (self::moduleApps(array_keys(KisaraAccess::apps())) as $app) {
            $decisions[$app] = $this->access->allows($app, $nip);
        }

        return self::present($decisions);
    }

    /**
     * Pure: KisaraAccess decisions (keyed by app) to the `/me` shape. Only
     * `allowed: true` enables a module; every denial reason (kill switch,
     * not participant, revoked, disabled account) is simply `enabled: false`.
     *
     * @param  array<string, array{allowed: bool, stage: ?int}>  $decisions
     * @return list<array{key: string, enabled: bool, stage: ?int}>
     */
    public static function present(array $decisions): array
    {
        $modules = [];
        foreach ($decisions as $app => $decision) {
            $key = self::moduleKey($app);
            if ($key === null) {
                continue;
            }
            $enabled = ($decision['allowed'] ?? false) === true;
            $modules[] = [
                'key' => $key,
                'enabled' => $enabled,
                'stage' => $enabled ? ($decision['stage'] ?? null) : null,
            ];
        }

        return $modules;
    }

    /** `kisara-app-attendance` => `attendance`; any other app key => null. */
    public static function moduleKey(string $app): ?string
    {
        if (! str_starts_with($app, self::APP_PREFIX)) {
            return null;
        }
        $key = substr($app, strlen(self::APP_PREFIX));

        return $key === '' ? null : $key;
    }

    /**
     * @param  list<string>  $appKeys
     * @return list<string>
     */
    public static function moduleApps(array $appKeys): array
    {
        return array_values(array_filter($appKeys, fn (string $app) => self::moduleKey($app) !== null));
    }

    /**
     * Pure: a non-negative integer version code from config/env, else 0.
     */
    public static function versionCode(mixed $value): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : 0;
    }
}
