<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use PHPUnit\Framework\TestCase;

/**
 * Who the Kisara mobile app is told it is, and whether it may continue.
 */
class KisaraAppMeLogicTest extends TestCase
{
    private const NIP = '199001012015011001';

    public function test_active_asn_with_nip_username_is_eligible(): void
    {
        $this->assertSame(['eligible' => true, 'reason' => null], KisaraAppIdentity::eligibility(['preferred_username' => self::NIP], true));
    }

    public function test_account_missing_from_the_snapshot_is_not_treated_as_disabled(): void
    {
        $this->assertTrue(KisaraAppIdentity::eligibility(['preferred_username' => self::NIP], null)['eligible']);
    }

    public function test_disabled_account_is_not_eligible(): void
    {
        $this->assertSame(
            ['eligible' => false, 'reason' => KisaraAppIdentity::ACCOUNT_DISABLED],
            KisaraAppIdentity::eligibility(['preferred_username' => self::NIP], false),
        );
    }

    public function test_username_that_is_not_a_nip_is_not_an_asn(): void
    {
        foreach ([null, '', 'admin', '12345', self::NIP.'0', 'x'.self::NIP, 123, []] as $bad) {
            $this->assertSame(
                ['eligible' => false, 'reason' => KisaraAppIdentity::NOT_ASN],
                KisaraAppIdentity::eligibility(['preferred_username' => $bad], true),
                var_export($bad, true),
            );
        }
        $this->assertFalse(KisaraAppIdentity::eligibility([], true)['eligible']);
    }

    // --- store reviewer account (D-15) ------------------------------------

    private static function reviewer(string $username = 'peninjau-kisara', array $roles = ['kisara-store-reviewer']): array
    {
        return ['preferred_username' => $username, 'sub' => 'sub-r', 'realm_access' => ['roles' => $roles]];
    }

    public function test_store_reviewer_with_the_role_is_eligible_without_a_nip(): void
    {
        $this->assertTrue(KisaraAppIdentity::isReviewer(self::reviewer()));
        $this->assertSame(['eligible' => true, 'reason' => null], KisaraAppIdentity::eligibility(self::reviewer(), null));
        $this->assertSame(KisaraAppIdentity::REVIEWER_NIP, KisaraAppIdentity::appNip(self::reviewer()));
        $this->assertNull(KisaraAppIdentity::nip(self::reviewer()), 'the reviewer has no NIP');
    }

    public function test_reviewer_is_read_from_claims_shaped_like_the_verifier_builds_them(): void
    {
        // CitizenJwtVerifier does `(array) JWT::decode(...)`: only the top level
        // is an array, realm_access stays an object.
        $claims = (array) json_decode('{"sub":"sub-r","preferred_username":"peninjau-kisara","realm_access":{"roles":["offline_access","kisara-store-reviewer"]}}');
        $this->assertIsObject($claims['realm_access']);
        $this->assertTrue(KisaraAppIdentity::isReviewer($claims));
        $this->assertSame(KisaraAppIdentity::REVIEWER_NIP, KisaraAppIdentity::appNip($claims));

        $admin = (array) json_decode('{"sub":"sub-a","preferred_username":"admin","realm_access":{"roles":["offline_access"]}}');
        $this->assertFalse(KisaraAppIdentity::isReviewer($admin));
        $this->assertSame(KisaraAppIdentity::NOT_ASN, KisaraAppIdentity::eligibility($admin, true)['reason']);
    }

    public function test_reviewer_role_never_changes_how_an_asn_is_seen(): void
    {
        $asn = self::reviewer(self::NIP);
        $this->assertFalse(KisaraAppIdentity::isReviewer($asn));
        $this->assertSame(self::NIP, KisaraAppIdentity::appNip($asn));
    }

    public function test_without_the_role_a_non_nip_account_stays_refused(): void
    {
        foreach ([self::reviewer('peninjau-kisara', []), self::reviewer('peninjau-kisara', ['offline_access']), ['preferred_username' => 'peninjau-kisara', 'realm_access' => 'kisara-store-reviewer'], ['preferred_username' => 'peninjau-kisara', 'realm_access' => ['roles' => 'kisara-store-reviewer']]] as $claims) {
            $this->assertFalse(KisaraAppIdentity::isReviewer($claims));
            $this->assertNull(KisaraAppIdentity::appNip($claims));
            $this->assertSame(KisaraAppIdentity::NOT_ASN, KisaraAppIdentity::eligibility($claims, true)['reason']);
        }
    }

    public function test_reviewer_sentinel_nip_can_never_be_a_real_nip(): void
    {
        // A NIP starts with a birth date (yyyymmdd), so eighteen zeros never is one.
        $this->assertSame('000000000000000000', KisaraAppIdentity::REVIEWER_NIP);
        $this->assertNull(KisaraAppIdentity::nip(['preferred_username' => KisaraAppIdentity::REVIEWER_NIP]), 'a token carrying the sentinel as username is not an ASN');
    }

    public function test_present_gives_the_reviewer_no_nip(): void
    {
        $this->assertNull(KisaraAppIdentity::present(self::reviewer() + ['name' => 'Peninjau Kisara'], null)['nip']);
    }

    public function test_app_endpoints_use_the_app_nip(): void
    {
        foreach (['MeController', 'DeviceController', 'LauncherController', 'NotificationPreferenceController'] as $controller) {
            $source = (string) file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/'.$controller.'.php');
            $this->assertStringContainsString('KisaraAppIdentity::appNip(', $source, $controller);
        }
        // Interest in attendance stays ASN-only: a reviewer must not move the count shown to BKPSDM.
        $interest = (string) file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/AttendanceInterestController.php');
        $this->assertStringContainsString('KisaraAppIdentity::nip($claims) === null', $interest);
    }

    public function test_an_account_that_is_not_eligible_loses_its_push_devices(): void
    {
        $this->assertTrue(KisaraAppIdentity::revokesDevices(KisaraAppIdentity::eligibility(['preferred_username' => self::NIP], false)));
        $this->assertTrue(KisaraAppIdentity::revokesDevices(KisaraAppIdentity::eligibility(['preferred_username' => 'admin'], true)));
        $this->assertFalse(KisaraAppIdentity::revokesDevices(KisaraAppIdentity::eligibility(['preferred_username' => self::NIP], true)));
        $this->assertFalse(KisaraAppIdentity::revokesDevices(KisaraAppIdentity::eligibility(['preferred_username' => self::NIP], null)), 'not yet in the snapshot is not disabled');
    }

    public function test_me_revokes_every_device_when_not_eligible(): void
    {
        $controller = file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/MeController.php');
        $this->assertMatchesRegularExpression('#KisaraAppIdentity::revokesDevices\(\$decision\)[^;]*\n[^;]*->revokeAll\(\$sub\)#', $controller);
    }

    public function test_me_tells_whether_login_approval_covers_this_account(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../src/Http/Api/KisaraApp/MeController.php');
        // FR-31: the same coverage rule LoginApprovals uses, the reviewer passed in so it is never covered.
        $this->assertMatchesRegularExpression(
            "#'login_approval' => \\\$this->approvals->coversAccount\\(\\\$nip, KisaraAppIdentity::isReviewer\\(\\\$claims\\)\\)#",
            $controller,
        );
    }

    public function test_present_returns_only_name_nip_opd_and_initials(): void
    {
        $claims = ['preferred_username' => self::NIP, 'name' => 'Budi Contoh', 'email' => 'x@example.test', 'sub' => 's-1', 'roles' => ['admin']];

        $this->assertSame(
            ['name' => 'Budi Contoh', 'nip' => self::NIP, 'opd' => 'Dinas Contoh', 'avatar_initials' => 'BC'],
            KisaraAppIdentity::present($claims, 'Dinas Contoh'),
        );
    }

    public function test_present_without_name_or_opd_gives_nulls_not_other_claims(): void
    {
        $this->assertSame(
            ['name' => null, 'nip' => self::NIP, 'opd' => null, 'avatar_initials' => ''],
            KisaraAppIdentity::present(['preferred_username' => self::NIP, 'email' => 'x@example.test'], null),
        );
        $this->assertNull(KisaraAppIdentity::present(['preferred_username' => self::NIP, 'name' => ''], '')['name']);
        $this->assertNull(KisaraAppIdentity::present(['preferred_username' => self::NIP], '')['opd']);
    }

    public function test_initials_take_first_and_last_word_and_survive_odd_names(): void
    {
        $this->assertSame('BC', KisaraAppIdentity::initials('Budi Santoso Contoh'));
        $this->assertSame('B', KisaraAppIdentity::initials('budi'));
        $this->assertSame('', KisaraAppIdentity::initials('   '));
        $this->assertSame("\u{c9}A", KisaraAppIdentity::initials("\u{e9}lan  Ahmad"));
    }
}
