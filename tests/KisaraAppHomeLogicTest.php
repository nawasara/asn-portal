<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\AttentionBuilder;
use Nawasara\AsnPortal\Services\LauncherCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Attention rules for GET /kisara-app/home and the launcher body shared with
 * GET /kisara/launcher. Fixtures are copies of the app contract (see
 * tests/fixtures/kisara-app/SOURCE.txt).
 */
class KisaraAppHomeLogicTest extends TestCase
{
    private const ITEM_KEYS = ['action', 'body', 'kind', 'title'];

    private const GOOD = ['passkeys' => 1, 'authenticators' => 1];

    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/fixtures/kisara-app/'.$name.'.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function kinds(array $items): array
    {
        return array_column($items, 'kind');
    }

    // ---- contract shape ----------------------------------------------------

    public function test_every_kind_matches_the_contract_fixture_shape(): void
    {
        $fixture = $this->fixture('home')['data']['attention'];

        $items = AttentionBuilder::compose(
            ['passkeys' => 0, 'authenticators' => 0],
            [['days_left' => 5, 'expires_at' => '2026-12-08T10:00:00+07:00']],
            1,
            1,
        );

        $this->assertSame(array_column($fixture, 'kind'), $this->kinds($items));

        foreach ($items as $i => $item) {
            $keys = array_keys($item);
            sort($keys);
            $this->assertSame(self::ITEM_KEYS, $keys);
            $this->assertSame(['label', 'route'], $this->sortedKeys($item['action']));
            $this->assertSame($fixture[$i]['action'], $item['action'], $item['kind']);
        }
    }

    public function test_texts_match_the_fixture_where_no_real_value_is_involved(): void
    {
        $fixture = $this->fixture('home')['data']['attention'];
        $items = AttentionBuilder::compose(
            ['passkeys' => 0, 'authenticators' => 0],
            [['days_left' => 5, 'expires_at' => '2026-12-08T10:00:00+07:00']],
            1,
            null,
        );

        foreach ($items as $i => $item) {
            $this->assertSame($fixture[$i]['title'], $item['title']);
            $this->assertSame($fixture[$i]['body'], $item['body']);
        }
    }

    public function test_nothing_to_report_matches_the_empty_fixture(): void
    {
        $this->assertSame($this->fixture('home-empty')['data']['attention'], AttentionBuilder::compose(self::GOOD, [], 0, 0));
    }

    private function sortedKeys(array $a): array
    {
        $keys = array_keys($a);
        sort($keys);

        return $keys;
    }

    // ---- passkey / 2FA -----------------------------------------------------

    public function test_no_passkey_raises_the_passkey_item_only(): void
    {
        $items = AttentionBuilder::compose(['passkeys' => 0, 'authenticators' => 1], [], 0, null);
        $this->assertSame([AttentionBuilder::KIND_PASSKEY_MISSING], $this->kinds($items));
    }

    public function test_no_authenticator_raises_the_2fa_item_only(): void
    {
        $items = AttentionBuilder::compose(['passkeys' => 2, 'authenticators' => 0], [], 0, null);
        $this->assertSame([AttentionBuilder::KIND_2FA_OFF], $this->kinds($items));
    }

    public function test_unknown_security_state_raises_nothing(): void
    {
        $this->assertSame([], AttentionBuilder::compose(null, [], 0, null));
    }

    // ---- VPN ---------------------------------------------------------------

    public function test_vpn_within_14_days_is_reported_with_real_values(): void
    {
        $items = AttentionBuilder::compose(self::GOOD, [['days_left' => 5, 'expires_at' => '2026-12-08T17:00:00+00:00']], 0, null);

        $this->assertSame('VPN berakhir 5 hari lagi', $items[0]['title']);
        // 17:00 UTC is already 9 Dec in WIB.
        $this->assertSame('Ajukan perpanjangan sebelum 9 Des.', $items[0]['body']);
    }

    public function test_vpn_boundaries(): void
    {
        $at = fn (int $d) => AttentionBuilder::compose(self::GOOD, [['days_left' => $d, 'expires_at' => null]], 0, null);

        $this->assertCount(1, $at(14));
        $this->assertCount(1, $at(0));
        $this->assertCount(0, $at(15));
        $this->assertCount(0, $at(-1));
        $this->assertSame('VPN berakhir hari ini', $at(0)[0]['title']);
    }

    public function test_only_the_soonest_vpn_is_reported(): void
    {
        $items = AttentionBuilder::compose(self::GOOD, [
            ['days_left' => 12, 'expires_at' => null],
            ['days_left' => 3, 'expires_at' => null],
        ], 0, null);

        $this->assertCount(1, $items);
        $this->assertSame('VPN berakhir 3 hari lagi', $items[0]['title']);
    }

    public function test_vpn_without_end_date_or_source_is_skipped(): void
    {
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, [['days_left' => null, 'expires_at' => null]], 0, null));
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, null, 0, null));
    }

    // ---- notices and PIC alerts ---------------------------------------------

    public function test_unacknowledged_notices_count_changes_the_body(): void
    {
        $one = AttentionBuilder::compose(self::GOOD, [], 1, null)[0];
        $many = AttentionBuilder::compose(self::GOOD, [], 3, null)[0];

        $this->assertSame(AttentionBuilder::KIND_NOTICE_UNACKNOWLEDGED, $one['kind']);
        $this->assertSame('Ada kabar keamanan yang perlu Anda baca.', $one['body']);
        $this->assertSame('Ada 3 kabar keamanan yang perlu Anda baca.', $many['body']);
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, [], 0, null));
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, [], null, null));
    }

    public function test_open_pic_alerts_are_reported_when_a_source_supplies_them(): void
    {
        $items = AttentionBuilder::compose(self::GOOD, [], 0, 2);

        $this->assertSame([AttentionBuilder::KIND_PIC_ALERT_OPEN], $this->kinds($items));
        $this->assertSame('/account/services/sites-servers', $items[0]['action']['route']);
        $this->assertSame([], AttentionBuilder::compose(self::GOOD, [], 0, 0));
    }

    public function test_one_failed_source_does_not_hide_the_others(): void
    {
        $items = AttentionBuilder::compose(null, [['days_left' => 2, 'expires_at' => null]], null, null);

        $this->assertSame([AttentionBuilder::KIND_VPN_EXPIRING], $this->kinds($items));
    }

    // ---- launcher ----------------------------------------------------------

    private function catalog(): array
    {
        $item = fn (string $id, string $section, int $order) => [
            'id' => $id, 'label' => ucfirst($id), 'name' => ucfirst($id), 'url' => "https://{$id}.example.test/",
            'icon' => null, 'icon_url' => null, 'abbreviation' => strtoupper(substr($id, 0, 2)),
            'color' => '#112233', 'section' => $section, 'order' => $order,
        ];

        return [
            ['audience' => 'all', 'resource' => $item('docs', 'workspace', 1)],
            ['audience' => 'mail', 'resource' => $item('mail', 'ecosystem', 2)],
            ['audience' => 'workspace-pilot', 'resource' => $item('sheets', 'workspace', 3)],
        ];
    }

    /**
     * Snapshot of the body LauncherController returned before it was
     * extracted into LauncherCatalog. The shape and key order must not move:
     * Mail, Workspace and Akun Kisara read it, and the ETag hashes it.
     */
    public function test_launcher_body_snapshot_is_unchanged(): void
    {
        $body = LauncherCatalog::present($this->catalog(), fn (?string $app) => $app !== 'mail', ['workspace' => 'Kisara Workspace'], 'Semua aplikasi', 'https://portal.example.test/apps');

        $expected = '{"data":{"sections":[{"id":"workspace","label":"Kisara Workspace"},{"id":"ecosystem","label":"ecosystem"}],'
            .'"items":[{"id":"docs","label":"Docs","name":"Docs","url":"https:\/\/docs.example.test\/","icon":null,"icon_url":null,"abbreviation":"DO","color":"#112233","section":"workspace","order":1},'
            .'{"id":"sheets","label":"Sheets","name":"Sheets","url":"https:\/\/sheets.example.test\/","icon":null,"icon_url":null,"abbreviation":"SH","color":"#112233","section":"workspace","order":3}],'
            .'"all_apps":{"label":"Semua aplikasi","url":"https:\/\/portal.example.test\/apps"}}}';

        $this->assertSame($expected, json_encode($body));
    }

    public function test_launcher_hides_items_the_person_may_not_use(): void
    {
        $asked = [];
        $body = LauncherCatalog::present($this->catalog(), function (?string $app) use (&$asked) {
            $asked[] = $app;

            return false;
        }, [], 'Semua aplikasi', '');

        $this->assertSame([], $body['data']['items']);
        // `workspace-pilot` is read as `workspace`; `all` asks with null.
        $this->assertSame([null, 'mail', 'workspace'], $asked);
    }

    public function test_launcher_shape_matches_the_contract_fixture(): void
    {
        $fixture = $this->fixture('launcher')['data'];
        $body = LauncherCatalog::present($this->catalog(), fn () => true, [], 'Semua aplikasi', 'https://portal.example.test/apps')['data'];

        $this->assertSame($this->sortedKeys($fixture), $this->sortedKeys($body));
        $this->assertSame($this->sortedKeys($fixture['sections'][0]), $this->sortedKeys($body['sections'][0]));
        $this->assertSame($this->sortedKeys($fixture['items'][0]), $this->sortedKeys($body['items'][0]));
        $this->assertSame($this->sortedKeys($fixture['all_apps']), $this->sortedKeys($body['all_apps']));
    }
}
