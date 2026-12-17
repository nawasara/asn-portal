<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\MailboxDirectory;
use Nawasara\AsnPortal\Support\KisaraAppDirectory as Directory;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use PHPUnit\Framework\TestCase;

/**
 * ASN directory in the Kisara app (FR-28, D-17, NFR-S14): what a search may
 * ask, what a row and a detail may show, opaque ids, and what is logged.
 */
class KisaraAppDirectoryLogicTest extends TestCase
{
    private const KEY = 'base64:dGVzdC1rZXktbm90LWEtcmVhbC1zZWNyZXQtMDEyMzQ1Njc=';

    private const NIP = '199001012015011001';

    // --- query rules ---------------------------------------------------------

    public function test_no_query_is_the_initial_list(): void
    {
        foreach ([null, '', '   ', "\t"] as $q) {
            $this->assertSame(['kind' => Directory::QUERY_NONE, 'terms' => []], Directory::parseQuery($q), var_export($q, true));
        }
    }

    public function test_three_letters_or_more_search_names(): void
    {
        $this->assertSame(['kind' => Directory::QUERY_TEXT, 'terms' => ['rin']], Directory::parseQuery('  rin '));
        $this->assertSame(['kind' => Directory::QUERY_TEXT, 'terms' => ['dinas', 'kominfo']], Directory::parseQuery('dinas   kominfo'));
    }

    public function test_six_digits_or_more_search_a_nip_prefix_spaces_ignored(): void
    {
        $this->assertSame(['kind' => Directory::QUERY_NIP, 'terms' => ['199001']], Directory::parseQuery('199001'));
        $this->assertSame(['kind' => Directory::QUERY_NIP, 'terms' => ['19900101']], Directory::parseQuery('1990 0101'));
        $this->assertSame(['kind' => Directory::QUERY_NIP, 'terms' => [self::NIP]], Directory::parseQuery(self::NIP));
    }

    public function test_short_queries_are_refused(): void
    {
        foreach (['ab', 'a', '12345', '12 34 5', 'é'] as $q) {
            $this->assertSame(Directory::QUERY_INVALID, Directory::parseQuery($q)['kind'], $q);
        }
    }

    public function test_letters_count_by_character_not_byte(): void
    {
        $this->assertSame(Directory::QUERY_INVALID, Directory::parseQuery('éé')['kind']);
        $this->assertSame(Directory::QUERY_TEXT, Directory::parseQuery('éèê')['kind']);
    }

    public function test_too_long_or_non_string_queries_are_refused(): void
    {
        $this->assertSame(Directory::QUERY_INVALID, Directory::parseQuery(str_repeat('a', Directory::MAX_QUERY_LENGTH + 1))['kind']);
        $this->assertSame(Directory::QUERY_INVALID, Directory::parseQuery(str_repeat('1', 19))['kind'], 'longer than a NIP');
        $this->assertSame(Directory::QUERY_INVALID, Directory::parseQuery(['rin'])['kind']);
        $this->assertSame(Directory::QUERY_TEXT, Directory::parseQuery(str_repeat('a', Directory::MAX_QUERY_LENGTH))['kind']);
    }

    public function test_text_search_uses_at_most_five_words(): void
    {
        $this->assertCount(Directory::MAX_TERMS, Directory::parseQuery('satu dua tiga empat lima enam tujuh')['terms']);
    }

    public function test_like_patterns_escape_wildcards(): void
    {
        $this->assertSame('%a\\%b\\_c\\\\d%', Directory::containsPattern('a%b_c\\d'));
        $this->assertSame('199001%', Directory::prefixPattern('199001'));
    }

    public function test_page_is_a_positive_integer_within_bounds(): void
    {
        $this->assertSame(1, Directory::parsePage(null));
        $this->assertSame(1, Directory::parsePage(''));
        $this->assertSame(3, Directory::parsePage('3'));
        $this->assertSame(Directory::MAX_PAGE, Directory::parsePage((string) Directory::MAX_PAGE));
        foreach (['0', '-1', 'x', '1.5', (string) (Directory::MAX_PAGE + 1), ['1']] as $bad) {
            $this->assertNull(Directory::parsePage($bad), var_export($bad, true));
        }
    }

    public function test_opd_filter_is_a_short_code(): void
    {
        $this->assertNull(Directory::parseOpd(null)['code']);
        $this->assertTrue(Directory::parseOpd('')['valid']);
        $this->assertSame('1.02.01', Directory::parseOpd(' 1.02.01 ')['code']);
        $this->assertFalse(Directory::parseOpd(str_repeat('x', 65))['valid']);
        $this->assertFalse(Directory::parseOpd(['a'])['valid']);
    }

    // --- page ----------------------------------------------------------------

    public function test_a_page_is_twenty_rows_and_the_extra_row_means_more(): void
    {
        $this->assertSame(20, Directory::PAGE_SIZE);
        $this->assertSame(21, Directory::fetchSize());
        $this->assertSame(40, Directory::offset(3));

        $rows = range(1, 21);
        $page = Directory::slice($rows);
        $this->assertCount(20, $page['rows']);
        $this->assertTrue($page['has_more']);

        $this->assertSame(['rows' => [1, 2], 'has_more' => false], Directory::slice([1, 2]));
    }

    public function test_only_the_unfiltered_initial_list_is_cached_per_page(): void
    {
        $none = Directory::parseQuery(null);
        $this->assertSame('nawasara-asn-portal:kisara-app:directory-initial:3', Directory::initialListCacheKey($none, null, 3));
        $this->assertNull(Directory::initialListCacheKey($none, '1.02', 1), 'OPD filter is served by an index');
        $this->assertNull(Directory::initialListCacheKey(Directory::parseQuery('rina'), null, 1), 'searches are not cached');
        $this->assertNull(Directory::initialListCacheKey(Directory::parseQuery('199001'), null, 1));
    }

    public function test_cached_rows_keep_only_list_fields(): void
    {
        $kept = Directory::listFields(self::row());

        $this->assertSame(['kc_id', 'first_name', 'last_name', 'nama', 'nama_jabatan', 'skpd', 'opd_name'], array_keys($kept));
        $this->assertSame(Directory::presentItem(self::row(), self::KEY), Directory::presentItem($kept, self::KEY));
    }

    // --- who is listed -------------------------------------------------------

    public function test_only_nip_accounts_other_than_the_reviewer_are_listed(): void
    {
        $this->assertTrue(Directory::isListedUsername(self::NIP));
        foreach (['admin', '', '12345', self::NIP.'1', KisaraAppIdentity::REVIEWER_NIP, 'peninjau-kisara'] as $u) {
            $this->assertFalse(Directory::isListedUsername($u), $u);
        }
    }

    public function test_listing_rule_stays_in_step_with_the_direktori_simas_tab(): void
    {
        $mine = (string) file_get_contents(__DIR__.'/../src/Services/KisaraApp/DirectorySearch.php');
        foreach (["->where('nawasara_keycloak_users.enabled', true)", "->whereRaw('LENGTH(nawasara_keycloak_users.username) = 18')", "->whereRaw(\"nawasara_keycloak_users.username REGEXP '^[0-9]{18}$'\")"] as $clause) {
            $this->assertStringContainsString($clause, $mine);
        }
        $this->assertStringContainsString('KisaraAppIdentity::REVIEWER_NIP', $mine);
        $this->assertStringNotContainsString('app(\\Nawasara\\Registry\\Services\\SimasDirectory', $mine, 'resolving it reads Vault per request');

        $registry = __DIR__.'/../../nawasara-registry/src/Services/SimasDirectory.php';
        if (! is_file($registry)) {
            $this->markTestSkipped('nawasara-registry is not checked out next to this package.');
        }
        $theirs = (string) file_get_contents($registry);
        foreach (["->where('nawasara_keycloak_users.enabled', true)", "->whereRaw('LENGTH(nawasara_keycloak_users.username) = 18')", "->whereRaw(\"nawasara_keycloak_users.username REGEXP '^[0-9]{18}$'\")"] as $clause) {
            $this->assertStringContainsString($clause, $theirs, 'SimasDirectory::asnQuery changed: update DirectorySearch::base()');
        }
    }

    // --- opaque ids ----------------------------------------------------------

    public function test_id_round_trips_and_does_not_reveal_the_row(): void
    {
        $id = Directory::encodeId(42, self::KEY);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $this->assertSame(42, Directory::decodeId($id, self::KEY));
        $this->assertSame($id, Directory::encodeId(42, self::KEY), 'stable');
        $this->assertNotSame($id, Directory::encodeId(43, self::KEY));
    }

    public function test_neighbouring_rows_have_unrelated_ids(): void
    {
        $a = Directory::encodeId(1000, self::KEY);
        $b = Directory::encodeId(1001, self::KEY);
        $this->assertNotSame(substr($a, 0, 16), substr($b, 0, 16));
    }

    public function test_forged_or_foreign_ids_decode_to_nothing(): void
    {
        $id = Directory::encodeId(42, self::KEY);
        $flipped = substr($id, 0, 31).($id[31] === '0' ? '1' : '0');

        foreach (['', 'abc', self::NIP, str_repeat('0', 32), strtoupper($id), $flipped, $id.'0'] as $bad) {
            $this->assertNull(Directory::decodeId($bad, self::KEY), $bad);
        }
        $this->assertNull(Directory::decodeId($id, self::KEY.'x'), 'another key');
    }

    public function test_id_needs_a_key(): void
    {
        $this->expectException(\RuntimeException::class);
        Directory::encodeId(1, '');
    }

    // --- what leaves the API -------------------------------------------------

    private static function row(array $overrides = []): array
    {
        return $overrides + [
            'kc_id' => 7,
            'username' => self::NIP,
            'email' => 'rina.pribadi@example.com',
            'first_name' => 'Rina',
            'last_name' => 'Wulandari',
            'nama' => 'Rina Wulandari, S.Kom.',
            'nama_jabatan' => 'Pranata Komputer Ahli Muda',
            'unit' => 'Bidang Aplikasi Informatika',
            'skpd' => 'DINAS KOMINFO',
            'opd_name' => 'Dinas Komunikasi dan Informatika',
            'attributes' => '{"phone":"08123"}',
        ];
    }

    public function test_list_row_has_exactly_id_name_jabatan_opd(): void
    {
        $item = Directory::presentItem(self::row(), self::KEY);

        $this->assertSame(['id', 'name', 'jabatan', 'opd'], array_keys($item));
        $this->assertSame(7, Directory::decodeId($item['id'], self::KEY));
        $this->assertSame('Rina Wulandari, S.Kom.', $item['name']);
        $this->assertSame('Pranata Komputer Ahli Muda', $item['jabatan']);
        $this->assertSame('Dinas Komunikasi dan Informatika', $item['opd']);
    }

    public function test_name_and_opd_fall_back_to_keycloak_and_simas_text(): void
    {
        $item = Directory::presentItem(self::row(['nama' => null, 'opd_name' => null, 'nama_jabatan' => '']), self::KEY);

        $this->assertSame('Rina Wulandari', $item['name']);
        $this->assertSame('DINAS KOMINFO', $item['opd']);
        $this->assertNull($item['jabatan']);
    }

    public function test_detail_has_exactly_the_d17_fields_with_the_account_email(): void
    {
        $detail = Directory::presentDetail(self::row(), null);

        $this->assertSame(['name', 'nip', 'jabatan', 'unit', 'opd', 'email', 'email_is_official'], array_keys($detail));
        $this->assertSame(self::NIP, $detail['nip']);
        $this->assertSame('Bidang Aplikasi Informatika', $detail['unit']);
        $this->assertSame('rina.pribadi@example.com', $detail['email']);
        $this->assertFalse($detail['email_is_official']);
    }

    public function test_kisara_mail_mailbox_wins_and_is_official(): void
    {
        $detail = Directory::presentDetail(self::row(), 'rina@ponorogo.go.id');

        $this->assertSame('rina@ponorogo.go.id', $detail['email']);
        $this->assertTrue($detail['email_is_official']);
    }

    public function test_no_email_at_all_is_null_and_not_official(): void
    {
        $detail = Directory::presentDetail(self::row(['email' => '  ']), null);

        $this->assertNull($detail['email']);
        $this->assertFalse($detail['email_is_official']);
    }

    // --- personal mailbox ----------------------------------------------------

    public function test_personal_mailbox_is_one_linked_to_this_nip_alone(): void
    {
        $linked = [
            'umum@ponorogo.go.id' => ['Rina', 'Budi'],
            'rina@ponorogo.go.id' => ['Rina'],
            'arsip@ponorogo.go.id' => ['Rina'],
            'hilang@ponorogo.go.id' => ['Rina'],
        ];
        $existing = ['umum@ponorogo.go.id', 'rina@ponorogo.go.id', 'arsip@ponorogo.go.id'];

        $this->assertSame('arsip@ponorogo.go.id', MailboxDirectory::pickPersonal($linked, $existing), 'alphabetical, existing accounts only');
        $this->assertNull(MailboxDirectory::pickPersonal(['umum@ponorogo.go.id' => ['Rina', 'Budi']], $existing), 'shared is not personal');
        $this->assertNull(MailboxDirectory::pickPersonal([], $existing));
    }

    public function test_all_personal_mailboxes_for_tte_leave_out_shared_and_missing_ones(): void
    {
        $linked = [
            'umum@ponorogo.go.id' => ['Rina', 'Budi'],
            'rina@ponorogo.go.id' => ['Rina'],
            'Arsip@ponorogo.go.id' => ['Rina'],
            'hilang@ponorogo.go.id' => ['Rina'],
        ];
        $existing = ['umum@ponorogo.go.id', 'RINA@ponorogo.go.id', 'arsip@ponorogo.go.id'];

        $this->assertSame(['arsip@ponorogo.go.id', 'rina@ponorogo.go.id'], MailboxDirectory::allPersonal($linked, $existing));
        $this->assertSame([], MailboxDirectory::allPersonal(['umum@ponorogo.go.id' => ['Rina', 'Budi']], $existing));
        $this->assertSame('arsip@ponorogo.go.id', MailboxDirectory::pickPersonal($linked, $existing), 'directory keeps the first one');
    }

    // --- logging (NFR-S14) ---------------------------------------------------

    public function test_log_context_never_carries_the_term(): void
    {
        $context = Directory::searchLogContext(Directory::parseQuery('wulandari'), true, 2, 20, true);

        $this->assertSame(['query_kind' => 'text', 'query_length' => 9, 'opd_filter' => true, 'page' => 2, 'results' => 20, 'has_more' => true], $context);
        $this->assertStringNotContainsString('wulandari', json_encode($context));

        $nip = Directory::searchLogContext(Directory::parseQuery(self::NIP), false, 1, 1, false);
        $this->assertStringNotContainsString(self::NIP, json_encode($nip));
        $this->assertSame('nip', $nip['query_kind']);
    }

    // --- wiring --------------------------------------------------------------

    public function test_routes_and_throttle_are_wired(): void
    {
        $routes = (string) file_get_contents(__DIR__.'/../routes/kisara-app.php');
        $this->assertStringContainsString("Route::get('/directory'", $routes);
        $this->assertStringContainsString("Route::get('/directory/{id}'", $routes);
        $this->assertStringContainsString("Route::get('/opds'", $routes);
        $this->assertStringContainsString('throttle:nawasara-kisara-app-directory', $routes);

        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString("RateLimiter::for('nawasara-kisara-app-directory'", $provider);
        $this->assertStringContainsString('KisaraAppDirectory::rateLimitKey(', $provider);

        $config = (string) file_get_contents(__DIR__.'/../config/nawasara-asn-portal.php');
        $this->assertStringContainsString("env('KISARA_APP_DIRECTORY_RATE_PER_MINUTE', 30)", $config);
    }

    public function test_rate_limit_is_30_per_minute_per_account(): void
    {
        $this->assertSame(30, Directory::perMinute(null));
        $this->assertSame(30, Directory::perMinute(0));
        $this->assertSame(10, Directory::perMinute('10'));
        $this->assertSame('kisara-app-directory:sub-1', Directory::rateLimitKey('sub-1', '192.0.2.1'));
        $this->assertSame('kisara-app-directory-ip:192.0.2.1', Directory::rateLimitKey(null, '192.0.2.1'));
    }

    public function test_no_export_route_exists(): void
    {
        $routes = (string) file_get_contents(__DIR__.'/../routes/kisara-app.php');
        preg_match_all("/Route::\\w+\\('(\\/(?:directory|opds)[^']*)'/", $routes, $m);
        $this->assertSame(['/directory', '/directory/{id}', '/opds'], $m[1]);
    }
}
