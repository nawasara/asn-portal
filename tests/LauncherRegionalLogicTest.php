<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Models\PortalApp;
use Nawasara\AsnPortal\Services\LauncherCatalog;
use PHPUnit\Framework\TestCase;

/**
 * The "regional" section of GET /kisara-app/launcher: SSO apps of regional
 * agencies that Portal ASN lists (active, show_in_portal) but that have no
 * place in the 9-dot menu. GET /kisara/launcher (server-to-server) must not
 * change.
 */
class LauncherRegionalLogicTest extends TestCase
{
    private const PREFIXES = ['kisara-'];

    private const LABELS = [
        'workspace' => 'Kisara Workspace',
        'ecosystem' => 'Ekosistem Kisara',
        'regional' => 'Aplikasi Perangkat Daerah',
    ];

    private function resource(string $slug, ?string $section, ?int $order = null, string $url = ''): array
    {
        return [
            'id' => $slug, 'label' => ucfirst($slug), 'name' => ucfirst($slug),
            'url' => $url !== '' ? $url : "https://{$slug}.example.test/",
            'icon' => null, 'icon_url' => null, 'abbreviation' => strtoupper(substr($slug, 0, 2)),
            'color' => '#112233', 'section' => $section, 'order' => $order,
        ];
    }

    /** A catalog row as LauncherCatalog reads it before the regional rule. */
    private function row(string $slug, int $sortOrder = 10, array $overrides = []): array
    {
        return array_merge([
            'audience' => 'all',
            'sort_order' => $sortOrder,
            'is_active' => true,
            'show_in_portal' => true,
            'resource' => $this->resource($slug, null),
        ], $overrides);
    }

    /** Launcher entries (the 9-dot menu) followed by regional entries. */
    private function catalog(): array
    {
        return array_merge(
            [
                ['audience' => 'all', 'resource' => $this->resource('docs', 'workspace', 10)],
                ['audience' => 'all', 'resource' => $this->resource('portal-asn', 'ecosystem', 30)],
            ],
            LauncherCatalog::regionalEntries([
                $this->row('rakaca', 20),
                $this->row('simashebat', 10),
            ], self::PREFIXES),
        );
    }

    private function ids(array $entries): array
    {
        return array_map(fn (array $e) => $e['resource']['id'] ?? $e['id'], $entries);
    }

    // ---- which apps are regional --------------------------------------------

    public function test_regional_entries_keep_active_portal_apps_without_a_launcher_section(): void
    {
        $entries = LauncherCatalog::regionalEntries([
            $this->row('sadap'),
            $this->row('inactive', 10, ['is_active' => false]),
            $this->row('hidden', 10, ['show_in_portal' => false]),
            $this->row('placed', 10, ['resource' => $this->resource('placed', 'ecosystem', 5)]),
        ], self::PREFIXES);

        $this->assertSame(['sadap'], $this->ids($entries));
    }

    public function test_kisara_products_are_excluded_by_slug_prefix(): void
    {
        $entries = LauncherCatalog::regionalEntries([
            $this->row('kisara-workspace'),
            $this->row('KISARA-Other'),
            $this->row('sipras'),
        ], self::PREFIXES);

        $this->assertSame(['sipras'], $this->ids($entries));
    }

    public function test_links_that_are_not_http_are_dropped_like_portal_asn_does(): void
    {
        $entries = LauncherCatalog::regionalEntries([
            $this->row('bad', 10, ['resource' => $this->resource('bad', null, null, 'javascript:alert(1)')]),
            $this->row('good'),
        ], self::PREFIXES);

        $this->assertSame(['good'], $this->ids($entries));
    }

    public function test_regional_entries_are_sorted_by_sort_order_then_name(): void
    {
        $entries = LauncherCatalog::regionalEntries([
            $this->row('zeta', 10),
            $this->row('beta', 20),
            $this->row('alpha', 10),
        ], self::PREFIXES);

        $this->assertSame(['alpha', 'zeta', 'beta'], $this->ids($entries));
        foreach ($entries as $entry) {
            $this->assertSame(PortalApp::SECTION_REGIONAL, $entry['resource']['section']);
            $this->assertSame(['audience', 'resource'], array_keys($entry));
        }
    }

    // ---- the app body ---------------------------------------------------------

    public function test_app_body_adds_the_regional_section_last_with_its_configured_label(): void
    {
        $body = LauncherCatalog::present($this->catalog(), fn () => true, self::LABELS, 'Semua aplikasi', '', true);

        $this->assertSame([
            ['id' => 'workspace', 'label' => 'Kisara Workspace'],
            ['id' => 'ecosystem', 'label' => 'Ekosistem Kisara'],
            ['id' => 'regional', 'label' => 'Aplikasi Perangkat Daerah'],
        ], $body['data']['sections']);
    }

    public function test_regional_items_follow_the_launcher_items_in_order(): void
    {
        $items = LauncherCatalog::present($this->catalog(), fn () => true, self::LABELS, 'Semua aplikasi', '', true)['data']['items'];

        $this->assertSame(['docs', 'portal-asn', 'simashebat', 'rakaca'], $this->ids($items));
        // Clients sort every item by `order`; regional ones come after the
        // highest launcher order so the home preview keeps Kisara first.
        $this->assertSame([10, 30, 31, 32], array_column($items, 'order'));
        $this->assertSame(['workspace', 'ecosystem', 'regional', 'regional'], array_column($items, 'section'));
    }

    public function test_regional_items_ignore_launcher_audience_like_portal_asn(): void
    {
        // Portal ASN shows its apps to every ASN; launcher_audience is a
        // 9-dot menu setting and has no say over a row outside that menu.
        $entries = LauncherCatalog::regionalEntries([
            $this->row('sadap', 10, ['audience' => 'workspace']),
            $this->row('sipras', 20, ['audience' => 'not-a-known-key']),
        ], self::PREFIXES);
        $catalog = array_merge(
            [['audience' => 'mail', 'resource' => $this->resource('mail', 'workspace', 10)]],
            $entries,
        );

        $items = LauncherCatalog::present($catalog, fn (?string $app) => $app === null, self::LABELS, '', '', true)['data']['items'];

        $this->assertSame(['all', 'all'], array_column($entries, 'audience'));
        $this->assertSame(['sadap', 'sipras'], $this->ids($items));
    }

    public function test_regional_orders_start_at_one_without_launcher_items(): void
    {
        $items = LauncherCatalog::present(
            LauncherCatalog::regionalEntries([$this->row('sadap'), $this->row('rakaca', 20)], self::PREFIXES),
            fn () => true, self::LABELS, '', '', true,
        )['data']['items'];

        $this->assertSame([1, 2], array_column($items, 'order'));
    }

    // ---- the server-to-server body does not move --------------------------------

    public function test_server_body_ignores_regional_entries(): void
    {
        $launcherOnly = array_slice($this->catalog(), 0, 2);

        $withRegional = LauncherCatalog::present($this->catalog(), fn () => true, self::LABELS, 'Semua aplikasi', 'https://portal.example.test/apps');
        $without = LauncherCatalog::present($launcherOnly, fn () => true, self::LABELS, 'Semua aplikasi', 'https://portal.example.test/apps');

        $this->assertSame(json_encode($without), json_encode($withRegional));
        $this->assertSame(['workspace', 'ecosystem'], array_column($withRegional['data']['sections'], 'id'));
    }

    // ---- caching ---------------------------------------------------------------

    public function test_etag_changes_when_the_regional_catalog_changes(): void
    {
        $before = LauncherCatalog::present($this->catalog(), fn () => true, self::LABELS, '', '', true);
        $catalog = $this->catalog();
        $catalog[] = LauncherCatalog::regionalEntries([$this->row('sadap', 30)], self::PREFIXES)[0];
        $after = LauncherCatalog::present($catalog, fn () => true, self::LABELS, '', '', true);

        $this->assertNotSame(LauncherCatalog::etag($before), LauncherCatalog::etag($after));
        $this->assertSame(LauncherCatalog::etag($before), LauncherCatalog::etag($before));
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{40}"$/', LauncherCatalog::etag($before));
    }

    public function test_cache_key_moved_with_the_new_catalog_shape(): void
    {
        // Entries cached by the previous release carry no regional rows.
        $this->assertNotSame('nawasara-asn-portal:launcher-catalog', PortalApp::LAUNCHER_CACHE_KEY);
    }

    // ---- wiring ------------------------------------------------------------------

    public function test_config_has_the_section_label_and_the_exclusion_rule(): void
    {
        $config = (string) file_get_contents(__DIR__.'/../config/nawasara-asn-portal.php');

        $this->assertStringContainsString("'regional_label' => 'Aplikasi Perangkat Daerah'", $config);
        $this->assertStringContainsString("'regional_exclude_slug_prefixes' => ['kisara-']", $config);
    }

    public function test_only_the_app_endpoint_asks_for_the_regional_section(): void
    {
        $app = (string) file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/LauncherController.php');
        $server = (string) file_get_contents(__DIR__.'/../src/Http/Api/LauncherController.php');

        $this->assertStringContainsString('$catalog->forNip($nip, includeRegional: true)', $app);
        $this->assertStringContainsString('$catalog->forNip($nip)', $server);
    }

    public function test_regional_is_not_a_section_admins_can_pick(): void
    {
        $this->assertSame('regional', PortalApp::SECTION_REGIONAL);
        $this->assertNotContains(PortalApp::SECTION_REGIONAL, PortalApp::LAUNCHER_SECTIONS);

        // The admin "Bagian" select lists launcher.sections; the regional
        // label must live outside it or admins would be offered a value
        // that validation then refuses.
        $config = (string) file_get_contents(__DIR__.'/../config/nawasara-asn-portal.php');
        preg_match("/'sections' => \[(.*?)\]/s", $config, $sections);
        $this->assertStringNotContainsString('regional', $sections[1] ?? '');
    }

    public function test_app_body_falls_back_to_the_default_regional_label(): void
    {
        $labels = ['workspace' => 'Kisara Workspace'];
        $body = LauncherCatalog::present([], fn () => true, $labels, '', '', true);

        $this->assertSame('Aplikasi Perangkat Daerah', $body['data']['sections'][2]['label']);
    }
}
