<?php

namespace Nawasara\AsnPortal\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Http\Resources\LauncherItemResource;
use Nawasara\AsnPortal\Models\PortalApp;

/**
 * Builds the 9-dot launcher for one ASN. Shared by the server-to-server
 * endpoint (GET /kisara/launcher, nws_ token) and the app endpoint
 * (GET /kisara-app/launcher, staff token), so both answer the same shape.
 *
 * An item whose audience is an app key (`workspace`, `mail`) is shown only
 * to whoever Akses Layanan Kisara lets use that app. Fail closed: any error
 * while asking hides the item.
 *
 * The app endpoint also gets the `regional` section (regionalEntries):
 * the SSO apps of regional agencies that Portal ASN lists. The
 * server-to-server body never contains it.
 *
 * The ETag is the hash of the body, so a caller revalidating with
 * If-None-Match gets a 304 until the catalog or the person's access changes.
 */
class LauncherCatalog
{
    public const DEFAULT_REGIONAL_LABEL = 'Aplikasi Perangkat Daerah';

    public const DEFAULT_REGIONAL_EXCLUDE_SLUG_PREFIXES = ['kisara-'];

    public function __construct(private readonly KisaraAccess $access) {}

    /**
     * The launcher body (`{data: ...}`) for one NIP. `$includeRegional` is
     * for the Kisara app only; the 9-dot web menu must stay as it is.
     */
    public function forNip(string $nip, bool $includeRegional = false): array
    {
        $allowed = [];
        $may = function (?string $app) use ($nip, &$allowed): bool {
            if ($app === null) {
                return true;
            }
            if (! array_key_exists($app, $allowed)) {
                try {
                    $allowed[$app] = $this->access->allows($app, $nip)['allowed'] === true;
                } catch (\Throwable $e) {
                    Log::warning('asn-portal: launcher access check failed, hiding the app', ['app' => $app, 'error' => $e->getMessage()]);
                    $allowed[$app] = false;
                }
            }

            return $allowed[$app];
        };

        return self::present(
            $this->catalog(),
            $may,
            (array) config('nawasara-asn-portal.launcher.sections', []) + [
                PortalApp::SECTION_REGIONAL => (string) config('nawasara-asn-portal.launcher.regional_label', self::DEFAULT_REGIONAL_LABEL),
            ],
            (string) config('nawasara-asn-portal.launcher.all_apps_label', 'Semua aplikasi'),
            (string) config('nawasara-asn-portal.launcher.all_apps_url'),
            $includeRegional,
        );
    }

    /**
     * Pure: filter the catalog by audience and shape the response body.
     *
     * Without `$includeRegional` the regional entries are dropped first, so
     * the server-to-server body is byte for byte what it was before they
     * existed. With it, the `regional` section comes last and its items get
     * an `order` after the highest launcher order: clients sort every item
     * by `order` (the app's home preview takes the first few), so Kisara
     * products stay first.
     *
     * @param  array<int, array{audience: string, resource: array<string, mixed>}>  $catalog
     * @param  callable(?string): bool  $may  whether the person may use an app key (null = everyone)
     * @param  array<string, string>  $sectionLabels
     */
    public static function present(array $catalog, callable $may, array $sectionLabels, string $allAppsLabel, string $allAppsUrl, bool $includeRegional = false): array
    {
        $isRegional = fn (array $item) => ($item['resource']['section'] ?? null) === PortalApp::SECTION_REGIONAL;
        $sections = PortalApp::LAUNCHER_SECTIONS;

        if ($includeRegional) {
            $sections[] = PortalApp::SECTION_REGIONAL;
            $sectionLabels += [PortalApp::SECTION_REGIONAL => self::DEFAULT_REGIONAL_LABEL];
            // Over the whole catalog, before the audience check, so the
            // numbers do not depend on who asks (gaps are harmless).
            $base = max([0, ...array_map(
                fn (array $item) => (int) ($item['resource']['order'] ?? 0),
                array_filter($catalog, fn (array $item) => ! $isRegional($item)),
            )]);
            $position = 0;
            foreach ($catalog as $i => $item) {
                if ($isRegional($item)) {
                    $catalog[$i]['resource']['order'] = $base + (++$position);
                }
            }
        } else {
            $catalog = array_filter($catalog, fn (array $item) => ! $isRegional($item));
        }

        $items = array_values(array_filter(
            $catalog,
            fn (array $item) => $may(PortalApp::audienceApp($item['audience'])),
        ));

        return ['data' => [
            'sections' => array_map(
                fn (string $id) => ['id' => $id, 'label' => (string) ($sectionLabels[$id] ?? $id)],
                $sections,
            ),
            'items' => array_map(fn (array $item) => $item['resource'], $items),
            'all_apps' => ['label' => $allAppsLabel, 'url' => $allAppsUrl],
        ]];
    }

    /**
     * Pure: rows Portal ASN lists that belong in the app's regional section,
     * in Portal ASN order (sort_order, then name), as catalog entries.
     *
     * The same visibility rule as Portal ASN (GET /public/apps plus the
     * portal's own link check): active, show_in_portal, an http(s) link.
     * Portal ASN shows these apps to every ASN with no audience or Akses
     * Layanan Kisara filter, so every entry gets audience `all`;
     * launcher_audience belongs to the 9-dot menu and is ignored here.
     * Left out: rows that already have a launcher_section (they are in the
     * Kisara sections) and Kisara products, recognised by a slug prefix from
     * config (`kisara-`), such as kisara-workspace whose Docs/Sheets/
     * Slides/Drive entries already cover it.
     *
     * @param  array<int, array{sort_order: int, is_active: bool, show_in_portal: bool, resource: array<string, mixed>}>  $rows
     * @param  list<string>  $excludedSlugPrefixes
     * @return array<int, array{audience: string, resource: array<string, mixed>}>
     */
    public static function regionalEntries(array $rows, array $excludedSlugPrefixes): array
    {
        $rows = array_filter($rows, function (array $row) use ($excludedSlugPrefixes): bool {
            $resource = $row['resource'];
            $slug = strtolower((string) ($resource['id'] ?? ''));

            foreach ($excludedSlugPrefixes as $prefix) {
                if ($prefix !== '' && str_starts_with($slug, strtolower((string) $prefix))) {
                    return false;
                }
            }

            return $row['is_active'] === true
                && $row['show_in_portal'] === true
                && ($resource['section'] ?? null) === null
                && preg_match('#^https?://#i', (string) ($resource['url'] ?? '')) === 1;
        });

        usort($rows, fn (array $a, array $b) => [(int) $a['sort_order'], mb_strtolower((string) $a['resource']['name'])]
            <=> [(int) $b['sort_order'], mb_strtolower((string) $b['resource']['name'])]);

        return array_map(fn (array $row) => [
            'audience' => PortalApp::AUDIENCE_ALL,
            'resource' => array_replace($row['resource'], ['section' => PortalApp::SECTION_REGIONAL]),
        ], $rows);
    }

    /** Pure: the quoted ETag of a launcher body. */
    public static function etag(array $body): string
    {
        return '"'.sha1(json_encode($body)).'"';
    }

    /** 200 with ETag, or 304 when the caller already holds this exact body. */
    public static function respond(Request $request, array $body): JsonResponse|Response
    {
        $etag = self::etag($body);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, max-age=300'];

        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304, $headers);
        }

        return response()->json($body, 200, $headers);
    }

    /**
     * Every launcher entry with its audience, in menu order (section first,
     * then launcher_sort), followed by the regional entries. Cached;
     * PortalApp clears it on save and delete, so a change to a regional app
     * shows up (and moves the ETag) like any launcher change. An unknown
     * audience value (not `all`, not an app key in config) is kept out
     * entirely: fail closed.
     *
     * @return array<int, array{audience: string, resource: array<string, mixed>}>
     */
    private function catalog(): array
    {
        return Cache::remember(PortalApp::LAUNCHER_CACHE_KEY, 300, function () {
            $rank = array_flip(PortalApp::LAUNCHER_SECTIONS);
            $launcher = PortalApp::query()->inLauncher()->get()
                ->filter(fn (PortalApp $app) => in_array(PortalApp::audienceApp((string) $app->launcher_audience) ?? PortalApp::AUDIENCE_ALL, PortalApp::launcherAudiences(), true))
                ->sortBy(fn (PortalApp $app) => [$rank[$app->launcher_section], $app->launcher_sort, $app->name])
                ->map(fn (PortalApp $app) => [
                    'audience' => $app->launcher_audience,
                    'resource' => (new LauncherItemResource($app))->resolve(),
                ])
                ->values()
                ->all();

            $regional = PortalApp::query()->inPortal()->whereNull('launcher_section')->get()
                ->map(fn (PortalApp $app) => [
                    'sort_order' => (int) $app->sort_order,
                    'is_active' => (bool) $app->is_active,
                    'show_in_portal' => (bool) $app->show_in_portal,
                    'resource' => (new LauncherItemResource($app))->resolve(),
                ])
                ->values()
                ->all();

            return [...$launcher, ...self::regionalEntries(
                $regional,
                (array) config('nawasara-asn-portal.launcher.regional_exclude_slug_prefixes', self::DEFAULT_REGIONAL_EXCLUDE_SLUG_PREFIXES),
            )];
        });
    }
}
