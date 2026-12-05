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
