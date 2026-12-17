<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\Tte\TteIdentity;
use Nawasara\AsnPortal\Support\Tte\TteStatusLookup;
use PHPUnit\Framework\TestCase;

/**
 * Status akun TTE saya (FR-37, D-21, D-22, D-26): which identities are tried
 * for the ASN's own account (official addresses only), in which order, and
 * how they are shown.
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

    public function test_masking_keeps_two_letters_at_each_end_of_a_long_local_part(): void
    {
        $this->assertSame('pe***oh@ponorogo.go.id', TteIdentity::maskEmail('pegawai.contoh@ponorogo.go.id'));
        $this->assertSame('pr***go@ponorogo.go.id', TteIdentity::maskEmail('pringgo@ponorogo.go.id'), 'seven characters: first two, last two');
        $this->assertSame('a***@ponorogo.go.id', TteIdentity::maskEmail('abcdef@ponorogo.go.id'), 'six characters or fewer: first character only');
        $this->assertSame('a***@ponorogo.go.id', TteIdentity::maskEmail('abcd@ponorogo.go.id'));
        $this->assertSame('a***@contoh.id', TteIdentity::maskEmail('a@contoh.id'));
        $this->assertSame('************0001', TteIdentity::maskNik(self::NIK));
        $this->assertSame('pe***oh@ponorogo.go.id', TteIdentity::mask('email', 'pegawai.contoh@ponorogo.go.id'));
        $this->assertSame('************0001', TteIdentity::mask('nik', self::NIK));
    }

    public function test_only_ponorogo_go_id_addresses_are_official(): void
    {
        $this->assertTrue(TteIdentity::isOfficialEmail('pegawai.contoh@ponorogo.go.id'));
        $this->assertTrue(TteIdentity::isOfficialEmail('Pegawai.Contoh@PONOROGO.GO.ID'));
        $this->assertFalse(TteIdentity::isOfficialEmail('pegawai@dinas.ponorogo.go.id'), 'exact domain, no subdomain');
        $this->assertFalse(TteIdentity::isOfficialEmail('pegawai@ponorogo.go.id.evil.test'));
        $this->assertFalse(TteIdentity::isOfficialEmail('pegawai@gmail.com'));
        $this->assertFalse(TteIdentity::isOfficialEmail(null));
    }

    public function test_own_candidates_are_official_mailbox_then_official_account_email_without_duplicates(): void
    {
        $this->assertSame([
            ['kind' => 'email', 'value' => 'pegawai.contoh@ponorogo.go.id'],
            ['kind' => 'email', 'value' => 'pegawai.lain@ponorogo.go.id'],
        ], TteIdentity::ownCandidates(['pegawai.contoh@ponorogo.go.id'], 'Pegawai.Lain@Ponorogo.go.id'));

        $this->assertSame(
            [['kind' => 'email', 'value' => 'pegawai.contoh@ponorogo.go.id']],
            TteIdentity::ownCandidates(['pegawai.contoh@ponorogo.go.id'], 'PEGAWAI.contoh@ponorogo.go.id'),
        );
        $this->assertSame(
            [['kind' => 'email', 'value' => 'pegawai.contoh@ponorogo.go.id']],
            TteIdentity::ownCandidates([], 'pegawai.contoh@ponorogo.go.id'),
        );
        $this->assertSame([], TteIdentity::ownCandidates([], 'pribadi@gmail.com'), 'a private address never goes to BSrE');
        $this->assertSame([], TteIdentity::ownCandidates([], 'bukan email'));
    }

    public function test_own_candidates_put_the_mailbox_named_after_the_asn_first_then_the_rest_alphabetically(): void
    {
        $this->assertSame([
            ['kind' => 'email', 'value' => 'santoso@ponorogo.go.id'],
            ['kind' => 'email', 'value' => 'arsip@ponorogo.go.id'],
            ['kind' => 'email', 'value' => 'helpdesk@ponorogo.go.id'],
        ], TteIdentity::ownCandidates(
            ['helpdesk@ponorogo.go.id', 'santoso@ponorogo.go.id', 'arsip@ponorogo.go.id'],
            null,
            'Dr. BUDI SANTOSO, S.Kom., M.T.',
        ));

        $this->assertSame(
            ['arsip@ponorogo.go.id', 'helpdesk@ponorogo.go.id', 'santoso@ponorogo.go.id'],
            array_column(TteIdentity::ownCandidates(['santoso@ponorogo.go.id', 'helpdesk@ponorogo.go.id', 'arsip@ponorogo.go.id'], null, null), 'value'),
            'without a name: alphabetical',
        );
    }

    public function test_a_name_match_is_a_local_part_containing_a_name_token_of_three_letters_or_more(): void
    {
        $this->assertSame(
            ['budi.santoso@ponorogo.go.id', 'an@ponorogo.go.id', 'cs@ponorogo.go.id'],
            array_column(TteIdentity::ownCandidates(['an@ponorogo.go.id', 'cs@ponorogo.go.id', 'budi.santoso@ponorogo.go.id'], null, 'AN BUDI'), 'value'),
            '"an" is too short to count as a name token',
        );
        $this->assertSame(['budi', 'santoso'], TteIdentity::nameTokens('Dr. H. BUDI SANTOSO, S.Kom., M.T.'));
        $this->assertSame(['ali'], TteIdentity::nameTokens('Drs. MOH. ALI'));
        $this->assertSame(['nurul', 'aini'], TteIdentity::nameTokens("nurul 'aini"));
        $this->assertSame([], TteIdentity::nameTokens(null));
    }

    public function test_own_candidates_list_the_account_email_after_the_mailboxes_and_ask_bsre_at_most_three_times(): void
    {
        $this->assertSame(
            ['arsip@ponorogo.go.id', 'helpdesk@ponorogo.go.id', 'pegawai.lain@ponorogo.go.id'],
            array_column(TteIdentity::ownCandidates(['helpdesk@ponorogo.go.id', 'arsip@ponorogo.go.id'], 'pegawai.lain@ponorogo.go.id', null), 'value'),
        );
        $this->assertSame(
            ['santoso@ponorogo.go.id', 'arsip@ponorogo.go.id', 'helpdesk@ponorogo.go.id'],
            array_column(TteIdentity::ownCandidates(
                ['zona@ponorogo.go.id', 'helpdesk@ponorogo.go.id', 'arsip@ponorogo.go.id', 'santoso@ponorogo.go.id'],
                'budi.lain@ponorogo.go.id',
                'BUDI SANTOSO',
            ), 'value'),
            'capped at three BSrE calls',
        );
    }

    public function test_own_candidates_never_include_a_mailbox_outside_the_official_domain(): void
    {
        $this->assertSame(
            ['santoso@ponorogo.go.id'],
            array_column(TteIdentity::ownCandidates(['santoso@dinas.ponorogo.go.id', 'santoso@gmail.com', 'santoso@ponorogo.go.id'], null, 'BUDI SANTOSO'), 'value'),
        );
    }

    public function test_the_registered_address_is_found_among_several_personal_mailboxes(): void
    {
        // Regression: only the first mailbox alphabetically was asked, so an ASN
        // registered under his named mailbox was shown NOT_REGISTERED.
        $answers = [
            'arsip@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'helpdesk@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'santoso@ponorogo.go.id' => self::ok('ISSUE'),
        ];
        $mailboxes = ['arsip@ponorogo.go.id', 'helpdesk@ponorogo.go.id', 'santoso@ponorogo.go.id'];

        $calls = [];
        $result = TteStatusLookup::run(TteIdentity::ownCandidates($mailboxes, null, 'BUDI SANTOSO'), self::checker($answers, $calls));
        $this->assertSame(['outcome' => 'ok', 'status' => 'ISSUE', 'matched_by' => 'email', 'masked_identity' => 'sa***so@ponorogo.go.id', 'checked' => ['emails' => 1]], $result);

        $calls = [];
        $result = TteStatusLookup::run(TteIdentity::ownCandidates($mailboxes, null, null), self::checker($answers, $calls));
        $this->assertSame('ISSUE', $result['status'], 'found without a name too, just later');
        $this->assertSame(['emails' => 3], $result['checked']);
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

    private static function candidates(): array
    {
        return TteIdentity::ownCandidates(['pegawai.contoh@ponorogo.go.id'], 'pegawai.lain@ponorogo.go.id');
    }

    public function test_first_registered_identity_wins_and_stops(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('ISSUE'),
        ], $calls));

        $this->assertSame(['outcome' => 'ok', 'status' => 'ISSUE', 'matched_by' => 'email', 'masked_identity' => 'pe***oh@ponorogo.go.id', 'checked' => ['emails' => 1]], $result);
        $this->assertCount(1, $calls);
    }

    public function test_account_email_is_tried_after_the_mailbox(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'pegawai.lain@ponorogo.go.id' => self::ok('EXPIRED'),
        ], $calls));

        $this->assertSame('EXPIRED', $result['status']);
        $this->assertSame('pe***in@ponorogo.go.id', $result['masked_identity']);
        $this->assertSame(['emails' => 2], $result['checked']);
    }

    public function test_all_not_registered(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
            'pegawai.lain@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
        ], $calls));

        $this->assertSame(['outcome' => 'ok', 'status' => 'NOT_REGISTERED', 'matched_by' => null, 'masked_identity' => null, 'checked' => ['emails' => 2]], $result);
    }

    public function test_an_unavailable_answer_is_never_folded_into_not_registered(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::UNAVAILABLE,
            'pegawai.lain@ponorogo.go.id' => self::ok('NOT_REGISTERED'),
        ], $calls));

        $this->assertSame(['outcome' => 'unavailable'], $result);
    }

    public function test_a_later_registered_answer_still_counts_after_an_unavailable_one(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(self::candidates(), self::checker([
            'pegawai.contoh@ponorogo.go.id' => self::UNAVAILABLE,
            'pegawai.lain@ponorogo.go.id' => self::ok('ISSUE'),
        ], $calls));

        $this->assertSame('ISSUE', $result['status']);
    }

    public function test_no_official_email_is_its_own_status_without_asking_bsre(): void
    {
        $calls = [];
        $result = TteStatusLookup::run(TteIdentity::ownCandidates([], 'pribadi@gmail.com'), self::checker([], $calls));

        $this->assertSame(['outcome' => 'ok', 'status' => 'NO_OFFICIAL_EMAIL', 'matched_by' => null, 'masked_identity' => null, 'checked' => ['emails' => 0]], $result);
        $this->assertSame([], $calls);
    }

    public function test_account_email_claim_is_used_only_when_verified(): void
    {
        $this->assertSame('pegawai.contoh@ponorogo.go.id', TteIdentity::verifiedClaimEmail(['email' => 'pegawai.contoh@ponorogo.go.id', 'email_verified' => true]));
        $this->assertNull(TteIdentity::verifiedClaimEmail(['email' => 'pegawai.contoh@ponorogo.go.id', 'email_verified' => false]));
        $this->assertNull(TteIdentity::verifiedClaimEmail(['email' => 'pegawai.contoh@ponorogo.go.id', 'email_verified' => 'true']), 'only a real boolean true');
        $this->assertNull(TteIdentity::verifiedClaimEmail(['email' => 'pegawai.contoh@ponorogo.go.id']));
        $this->assertNull(TteIdentity::verifiedClaimEmail(['email' => ['x'], 'email_verified' => true]));
    }

    public function test_a_failed_mailbox_lookup_never_ends_as_not_registered_or_no_official_email(): void
    {
        $ok = fn (string $status) => ['outcome' => 'ok', 'status' => $status, 'matched_by' => null, 'masked_identity' => null, 'checked' => ['emails' => 0]];

        $this->assertTrue(TteStatusLookup::incomplete($ok('NOT_REGISTERED'), true));
        $this->assertTrue(TteStatusLookup::incomplete($ok('NO_OFFICIAL_EMAIL'), true));
        $this->assertFalse(TteStatusLookup::incomplete($ok('ISSUE'), true), 'a registered answer from the account email stands');
        $this->assertFalse(TteStatusLookup::incomplete($ok('NOT_REGISTERED'), false));
        $this->assertFalse(TteStatusLookup::incomplete(['outcome' => 'unavailable'], true));
    }
}
