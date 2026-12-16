<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\Tte\TteIdentity;
use Nawasara\AsnPortal\Support\Tte\TteStatusLookup;
use PHPUnit\Framework\TestCase;

/**
 * Status akun TTE saya (FR-37, D-21, D-22): which identities are tried for
 * the ASN's own account, in which order, and how they are shown.
 */
class TteStatusLogicTest extends TestCase
{
    private const NIK = '3502011234560001';

    public function test_nik_must_be_sixteen_digits(): void
    {
        $this->assertTrue(TteIdentity::validNik(self::NIK));
        $this->assertFalse(TteIdentity::validNik('350201123456000'));
        $this->assertFalse(TteIdentity::validNik('35020112345600011'));
        $this->assertFalse(TteIdentity::validNik('3502O11234560001'));
        $this->assertFalse(TteIdentity::validNik('0000000000000000'));
        $this->assertFalse(TteIdentity::validNik(3502011234560001));
        $this->assertFalse(TteIdentity::validNik(null));
    }

    public function test_email_is_trimmed_lowercased_and_validated(): void
    {
        $this->assertSame('pegawai.contoh@ponorogo.go.id', TteIdentity::normalizeEmail('  Pegawai.Contoh@Ponorogo.go.id '));
        $this->assertNull(TteIdentity::normalizeEmail('not an email'));
        $this->assertNull(TteIdentity::normalizeEmail(''));
        $this->assertNull(TteIdentity::normalizeEmail(null));
    }

    public function test_masking(): void
    {
        $this->assertSame('pe***@ponorogo.go.id', TteIdentity::maskEmail('pegawai.contoh@ponorogo.go.id'));
        $this->assertSame('a***@contoh.id', TteIdentity::maskEmail('a@contoh.id'));
        $this->assertSame('************0001', TteIdentity::maskNik(self::NIK));
        $this->assertSame('pe***@ponorogo.go.id', TteIdentity::mask('email', 'pegawai.contoh@ponorogo.go.id'));
        $this->assertSame('************0001', TteIdentity::mask('nik', self::NIK));
    }

    public function test_own_candidates_are_mailbox_then_account_email_then_nik_without_duplicates(): void
    {
        $this->assertSame([
            ['kind' => 'email', 'value' => 'pegawai.contoh@ponorogo.go.id'],
            ['kind' => 'email', 'value' => 'pribadi@contoh.id'],
            ['kind' => 'nik', 'value' => self::NIK],
        ], TteIdentity::ownCandidates('pegawai.contoh@ponorogo.go.id', 'Pribadi@Contoh.id', self::NIK));

        $this->assertSame(
            [['kind' => 'email', 'value' => 'pegawai.contoh@ponorogo.go.id']],
            TteIdentity::ownCandidates('pegawai.contoh@ponorogo.go.id', 'PEGAWAI.contoh@ponorogo.go.id', null),
        );
        $this->assertSame([], TteIdentity::ownCandidates(null, 'bukan email', null));
    }

    /** @param  array<string, array>  $answers  value => client result */
    private static function checker(array $answers, array &$calls): callable
    {
        return function (string $kind, string $value) use ($answers, &$calls) {
            $calls[] = $kind.':'.$value;

            return $answers[$value];
        };
    }

    private static function ok(string $status): array
    {
        return ['outcome' => 'ok', 'status' => $status, 'status_code' => null, 'message' => null];
    }

    private const UNAVAILABLE = ['outcome' => 'unavailable', 'reason' => 'transport'];

    private static function candidates(bool $withNik = false): array
    {
        return TteIdentity::ownCandidates('pegawai.contoh@ponorogo.go.id', 'pribadi@contoh.id', $withNik ? self::NIK : null);
    }

    public function test_first_registered_identity_wins_and_stops(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(true), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('ISSUE'),
        ], $calls));

        $this->assertSame(['outcome' => 'ok', 'status' => 'ISSUE', 'matched_by' => 'email', 'masked_identity' => 'pe***@ponorogo.go.id', 'checked' => ['emails' => 1, 'nik' => false]], $result);
        $this->assertCount(1, $calls);
    }

    public function test_account_email_is_tried_after_the_mailbox(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'pribadi@contoh.id' => self::ok('EXPIRED'),
        ], $calls));

        $this->assertSame('EXPIRED', $result['status']);
        $this->assertSame('pr***@contoh.id', $result['masked_identity']);
        $this->assertSame(['emails' => 2, 'nik' => false], $result['checked']);
    }

    public function test_nik_is_tried_last(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(true), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'pribadi@contoh.id' => self::ok('NOT_REGISTERED'),
            self::NIK => self::ok('SUSPEND'),
        ], $calls));

        $this->assertSame(['outcome' => 'ok', 'status' => 'SUSPEND', 'matched_by' => 'nik', 'masked_identity' => '************0001', 'checked' => ['emails' => 2, 'nik' => true]], $result);
    }

    public function test_all_not_registered(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'pribadi@contoh.id' => self::ok('NOT_REGISTERED'),
        ], $calls));

        $this->assertSame(['outcome' => 'ok', 'status' => 'NOT_REGISTERED', 'matched_by' => null, 'masked_identity' => null, 'checked' => ['emails' => 2, 'nik' => false]], $result);
    }

    public function test_an_unavailable_answer_is_never_folded_into_not_registered(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::UNAVAILABLE,
            'pribadi@contoh.id' => self::ok('NOT_REGISTERED'),
        ], $calls));

        $this->assertSame(['outcome' => 'unavailable'], $result);
    }

    public function test_a_later_registered_answer_still_counts_after_an_unavailable_one(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::UNAVAILABLE,
            'pribadi@contoh.id' => self::ok('ISSUE'),
        ], $calls));

        $this->assertSame('ISSUE', $result['status']);
    }

    public function test_no_identity_at_all_is_not_registered_with_nothing_checked(): void
    {
        $calls = [];
        $result = TteStatusLookup::run([], self::checker([], $calls));

        $this->assertSame('NOT_REGISTERED', $result['status']);
        $this->assertSame(['emails' => 0, 'nik' => false], $result['checked']);
        $this->assertSame([], $calls);
    }
}
