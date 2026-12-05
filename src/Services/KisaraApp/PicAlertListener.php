<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\SiteDirectory;
use Nawasara\AsnPortal\Support\SiteHost;

/**
 * `pic.alert` notices for sites whose Uptime Kuma monitor goes down or comes
 * back (FR-15).
 *
 * Source: nawasara/alerting fires AlertFired / AlertResolved; nawasara/uptime
 * raises rule `uptime.monitor.down` on target type `UptimeMonitor` (target id
 * = Kuma id, or the row id when there is none). Nothing in those packages is
 * changed. The monitor's host is matched to registry assets of the site types
 * (same rule as SiteDirectory), and the notice goes to every PIC of such an
 * asset (assignments.user.keycloak_id), primary and backup.
 *
 * Servers (Proxmox) have no down/up event in any package yet, so only sites
 * are covered; see the README.
 *
 * Flaps: one notice per (monitor, direction) per 10 minutes (Cache::add).
 * Open alerts for the home list (`pic_alert_open`) are the firing states of
 * that rule whose host is one of the caller's sites.
 */
class PicAlertListener
{
    public const TOPIC = 'pic.alert';

    public const RULE_KEY = 'uptime.monitor.down';

    public const TARGET_TYPE = 'UptimeMonitor';

    public const FLAP_WINDOW_SECONDS = 600;

    public const KIND_DOWN = 'down';

    public const KIND_UP = 'up';

    public function __construct(private readonly KisaraAppNotifier $notifier) {}

    public function handleFired(\Nawasara\Alerting\Events\AlertFired $event): void
    {
        $this->handle(self::KIND_DOWN, (string) $event->state->rule_key, (string) $event->state->target_type, (string) $event->state->target_id);
    }

    public function handleResolved(\Nawasara\Alerting\Events\AlertResolved $event): void
    {
        $this->handle(self::KIND_UP, (string) $event->state->rule_key, (string) $event->state->target_type, (string) $event->state->target_id);
    }

    private function handle(string $kind, string $ruleKey, string $targetType, string $targetId): void
    {
        if (! self::isSiteDownRule($ruleKey, $targetType)) {
            return;
        }

        $started = microtime(true);

        try {
            $host = $this->hostOfMonitor($targetId);

            if ($host === null) {
                Log::info('kisara_app.pic_alert.skipped', ['kind' => $kind, 'reason' => 'no_host']);

                return;
            }

            if (! Cache::add(self::flapKey($kind, $targetId), 1, self::FLAP_WINDOW_SECONDS)) {
                Log::info('kisara_app.pic_alert.skipped', ['kind' => $kind, 'reason' => 'flap']);

                return;
            }

            $subs = $this->picSubs($host);

            foreach ($subs as $sub) {
                $this->notifier->send($sub, self::TOPIC, self::title($kind), $host, ['type' => 'site', 'id' => $host]);
            }

            Log::info('kisara_app.pic_alert.completed', [
                'kind' => $kind,
                'recipients' => count($subs),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
        } catch (\Throwable $e) {
            // An alert must never fail because a notice could not go out.
            Log::error('kisara_app.pic_alert.failed', ['kind' => $kind, 'error' => $e::class]);
        }
    }

    /** Open alerts on the caller's sites, for the home list. 0 when nothing fires. */
    public function openCountFor(string $sub): int
    {
        if (! class_exists(\Nawasara\Alerting\Models\AlertState::class)) {
            return 0;
        }

        $targets = \Nawasara\Alerting\Models\AlertState::query()
            ->firing()
            ->where('rule_key', self::RULE_KEY)
            ->where('target_type', self::TARGET_TYPE)
            ->pluck('target_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        if ($targets === []) {
            return 0;
        }

        $firingHosts = [];
        foreach ($targets as $target) {
            $host = $this->hostOfMonitor($target);
            if ($host !== null) {
                $firingHosts[] = $host;
            }
        }

        return self::countOpen($firingHosts, $this->siteHostsOf($sub));
    }

    /**
     * Pure. Distinct firing hosts that are also the caller's hosts.
     *
     * @param  list<string>  $firingHosts
     * @param  list<string>  $ownHosts
     */
    public static function countOpen(array $firingHosts, array $ownHosts): int
    {
        return count(array_intersect(array_unique($firingHosts), array_unique($ownHosts)));
    }

    public static function isSiteDownRule(string $ruleKey, string $targetType): bool
    {
        return $ruleKey === self::RULE_KEY && $targetType === self::TARGET_TYPE;
    }

    public static function title(string $kind): string
    {
        return $kind === self::KIND_UP ? 'Layanan pulih' : 'Layanan bermasalah';
    }

    public static function flapKey(string $kind, string $targetId): string
    {
        return "kisara_app.pic_alert:{$kind}:{$targetId}";
    }

    private function hostOfMonitor(string $targetId): ?string
    {
        $model = \Nawasara\Uptime\Models\UptimeMonitor::class;

        if (! class_exists($model)) {
            return null;
        }

        $monitor = $model::query()->where('kuma_id', $targetId)->first() ?? $model::query()->find($targetId);

        return $monitor === null ? null : (SiteHost::normalize($monitor->url) ?? SiteHost::normalize($monitor->hostname));
    }

    /** @return list<string> Keycloak subs of every PIC of a site asset on this host */
    private function picSubs(string $host): array
    {
        $asset = \Nawasara\Registry\Models\Asset::class;

        if (! class_exists($asset)) {
            return [];
        }

        $subs = [];

        $asset::query()
            ->whereIn('type', SiteDirectory::ASSET_TYPES)
            ->where('status', 'active')
            ->where('identifier', 'like', '%'.$host.'%')
            ->with('assignments.user:id,keycloak_id')
            ->get()
            ->filter(fn ($a) => SiteHost::normalize($a->identifier) === $host)
            ->each(function ($a) use (&$subs) {
                foreach ($a->assignments as $assignment) {
                    $sub = (string) ($assignment->user?->keycloak_id ?? '');
                    if ($sub !== '') {
                        $subs[$sub] = true;
                    }
                }
            });

        return array_keys($subs);
    }

    /** @return list<string> */
    private function siteHostsOf(string $sub): array
    {
        if (! class_exists(\Nawasara\Registry\Services\AssetAssignmentService::class)) {
            return [];
        }

        return app(\Nawasara\Registry\Services\AssetAssignmentService::class)
            ->assetsForKeycloakSub($sub, SiteDirectory::ASSET_TYPES)
            ->map(fn ($a) => SiteHost::normalize($a->identifier))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
