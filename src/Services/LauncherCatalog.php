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
 * The ETag is the hash of the body, so a caller revalidating with
 * If-None-Match gets a 304 until the catalog or the person's access changes.
 */
class LauncherCatalog
{
    public function __construct(private readonly KisaraAccess $access) {}

    /** The launcher body (`{data: ...}`) for one NIP. */
    public function forNip(string $nip): array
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
            (array) config('nawasara-asn-portal.launcher.sections', []),
            (string) config('nawasara-asn-portal.launcher.all_apps_label', 'Semua aplikasi'),
            (string) config('nawasara-asn-portal.launcher.all_apps_url'),
        );
    }

    /**
     * Pure: filter the catalog by audience and shape the response body.
     *
     * @param  array<int, array{audience: string, resource: array<string, mixed>}>  $catalog
     * @param  callable(?string): bool  $may  whether the person may use an app key (null = everyone)
     * @param  array<string, string>  $sectionLabels
     */
    public static function present(array $catalog, callable $may, array $sectionLabels, string $allAppsLabel, string $allAppsUrl): array
    {
        $items = array_values(array_filter(
            $catalog,
            fn (array $item) => $may(PortalApp::audienceApp($item['audience'])),
        ));

        return ['data' => [
            'sections' => array_map(
                fn (string $id) => ['id' => $id, 'label' => (string) ($sectionLabels[$id] ?? $id)],
                PortalApp::LAUNCHER_SECTIONS,
            ),
            'items' => array_map(fn (array $item) => $item['resource'], $items),
            'all_apps' => ['label' => $allAppsLabel, 'url' => $allAppsUrl],
        ]];
    }

    /** 200 with ETag, or 304 when the caller already holds this exact body. */
    public static function respond(Request $request, array $body): JsonResponse|Response
    {
        $etag = '"'.sha1(json_encode($body)).'"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'private, max-age=300'];

        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304, $headers);
        }

        return response()->json($body, 200, $headers);
    }

    /**
     * Every launcher entry with its audience, in menu order (section first,
     * then launcher_sort). Cached; PortalApp clears it on save and delete.
     * An unknown audience value (not `all`, not an app key in config) is
     * kept out entirely: fail closed.
     *
     * @return array<int, array{audience: string, resource: array<string, mixed>}>
     */
    private function catalog(): array
    {
        return Cache::remember(PortalApp::LAUNCHER_CACHE_KEY, 300, function () {
            $rank = array_flip(PortalApp::LAUNCHER_SECTIONS);

            return PortalApp::query()->inLauncher()->get()
                ->filter(fn (PortalApp $app) => in_array(PortalApp::audienceApp((string) $app->launcher_audience) ?? PortalApp::AUDIENCE_ALL, PortalApp::launcherAudiences(), true))
                ->sortBy(fn (PortalApp $app) => [$rank[$app->launcher_section], $app->launcher_sort, $app->name])
                ->map(fn (PortalApp $app) => [
                    'audience' => $app->launcher_audience,
                    'resource' => (new LauncherItemResource($app))->resolve(),
                ])
                ->values()
                ->all();
        });
    }
}
