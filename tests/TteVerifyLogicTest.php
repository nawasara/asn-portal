<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\Tte\TteNames;
use Nawasara\AsnPortal\Support\Tte\TtePdf;
use Nawasara\AsnPortal\Support\Tte\TteVerifyPresenter;
use PHPUnit\Framework\TestCase;

/**
 * Cek keaslian dokumen TTE (FR-36): what the app is told about a BSrE
 * verification, which upload is accepted, and when a signature counts as the
 * ASN's own (to record their certificate's end date).
 */
class TteVerifyLogicTest extends TestCase
{
    private static function body(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/fixtures/tte/'.$name), true);
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-16T05:00:00+00:00');
    }

    public function test_valid_three_signers_are_presented_oldest_first(): void
    {
        $result = TteVerifyPresenter::present(self::body('verify-valid-3-signers.json'), self::now());

        $this->assertSame('VALID', $result['conclusion']);
        $this->assertSame('Dokumen valid, Sertifikat yang digunakan terpercaya', $result['description']);
        $this->assertSame(3, $result['signature_count']);
        $this->assertSame(['Siti Contoh', 'Andi Contoh', 'BUDI CONTOH S'], array_column($result['signatures'], 'signer_name'));
    }

    public function test_signature_fields_are_normalized_and_null_strings_cleaned(): void
    {
        $first = TteVerifyPresenter::present(self::body('verify-valid-3-signers.json'), self::now())['signatures'][0];

        $this->assertSame([
            'signer_name' => 'Siti Contoh',
            'signed_at' => '2026-10-01T06:17:21+00:00',
            'reason' => null,
            'location' => null,
            'integrity_valid' => true,
            'certificate_trusted' => true,
            'modified' => false,
            'timestamp_by' => 'Timestamp Authority BSRE BSSN',
            'timestamped_at' => '2026-10-01T06:17:33+00:00',
            'cert_not_before' => '2025-08-27T08:09:13+00:00',
            'cert_not_after' => '2027-08-27T08:09:12+00:00',
            'cert_expired_after_signing' => false,
        ], $first);
    }

    public function test_signer_certificate_that_ended_after_signing_is_flagged(): void
    {
        $signatures = TteVerifyPresenter::present(self::body('verify-valid-3-signers.json'), self::now())['signatures'];
        $byName = array_column($signatures, null, 'signer_name');

        // Signed 1 Oct 2026, certificate ended 15 Oct 2026, checked 16 Dec 2026.
        $this->assertTrue($byName['BUDI CONTOH S']['cert_expired_after_signing']);
        $this->assertSame('2026-10-15T03:39:04+00:00', $byName['BUDI CONTOH S']['cert_not_after'], 'the signer certificate, not the CA chain');
        $this->assertTrue($byName['Andi Contoh']['cert_expired_after_signing']);
        $this->assertFalse($byName['Siti Contoh']['cert_expired_after_signing']);
    }

    public function test_no_signature(): void
    {
        $result = TteVerifyPresenter::present(self::body('verify-no-signature.json'), self::now());

        $this->assertSame(['conclusion' => 'NO_SIGNATURE', 'description' => 'Dokumen tidak memiliki tandatangan elektronik', 'signature_count' => 0, 'signatures' => []], $result);
    }

    public function test_odd_conclusion_and_missing_fields_do_not_break(): void
    {
        $result = TteVerifyPresenter::present([
            'conclusion' => 'not a code <script>',
            'signatureInformations' => [['signerName' => 'null', 'signatureDate' => 'garbage', 'certificateDetails' => 'x']],
        ], self::now());

        $this->assertSame('UNKNOWN', $result['conclusion']);
        $this->assertSame(1, $result['signature_count'], 'count falls back to the list');
        $this->assertNull($result['signatures'][0]['signer_name']);
        $this->assertNull($result['signatures'][0]['signed_at']);
        $this->assertNull($result['signatures'][0]['cert_not_after']);
        $this->assertFalse($result['signatures'][0]['integrity_valid'], 'a missing flag is never shown as valid');
        $this->assertFalse($result['signatures'][0]['cert_expired_after_signing']);
    }

    public function test_own_certificate_is_found_by_name_without_academic_titles(): void
    {
        $body = self::body('verify-valid-3-signers.json');

        $this->assertSame('2027-08-27T08:09:12+00:00', TteVerifyPresenter::ownCertificateNotAfter($body, 'Dr. Siti Contoh, S.Kom., M.T.')?->format(DATE_ATOM));
        $this->assertSame('2026-10-15T03:39:04+00:00', TteVerifyPresenter::ownCertificateNotAfter($body, 'Budi Contoh S.')?->format(DATE_ATOM));
        $this->assertNull(TteVerifyPresenter::ownCertificateNotAfter($body, 'Siti Contohwati'));
        $this->assertNull(TteVerifyPresenter::ownCertificateNotAfter($body, ''));
    }

    public function test_own_certificate_needs_a_sound_signature(): void
    {
        $body = self::body('verify-valid-3-signers.json');
        foreach ($body['signatureInformations'] as $i => $signature) {
            if ($signature['signerName'] === 'Siti Contoh') {
                $body['signatureInformations'][$i]['modified'] = true;
            }
        }

        $this->assertNull(TteVerifyPresenter::ownCertificateNotAfter($body, 'Siti Contoh'));
    }

    public function test_own_certificate_picks_the_latest_end_date_when_signed_twice(): void
    {
        $body = self::body('verify-valid-3-signers.json');
        $second = $body['signatureInformations'][1];
        $second['certificateDetails'][0]['notAfterDate'] = '2028-01-01T00:00:00.000+00:00';
        array_unshift($body['signatureInformations'], $second);

        $this->assertSame('2028-01-01T00:00:00+00:00', TteVerifyPresenter::ownCertificateNotAfter($body, 'Siti Contoh')?->format(DATE_ATOM));
    }

    public function test_names_are_normalized_for_matching(): void
    {
        $this->assertSame('siti contoh', TteNames::normalize('Dr. Siti Contoh, S.Kom., M.T.'));
        $this->assertSame('siti contoh', TteNames::normalize('  SITI   CONTOH '));
        $this->assertSame('andi contoh', TteNames::normalize('H. Andi Contoh, S.H.'));
        $this->assertSame('siti contoh', TteNames::normalize('Ir. Hj. Siti Contoh M.Si'));
        $this->assertSame('siti contoh', TteNames::normalize('Prof. Dr. Ir. Siti Contoh'));
        $this->assertSame('muh andi contoh', TteNames::normalize('Muh. Andi Contoh'), 'a shortened first name is a name, not a title');
        $this->assertSame('budi contoh s', TteNames::normalize('BUDI CONTOH S'));
        $this->assertSame('', TteNames::normalize('Dr.'));
    }

    public function test_names_match_only_when_equal_after_normalizing(): void
    {
        $this->assertTrue(TteNames::matches('Siti Contoh', 'drs. SITI CONTOH, M.Si.'));
        $this->assertFalse(TteNames::matches('Budi Contoh', 'BUDI CONTOH S'));
        $this->assertFalse(TteNames::matches('', ''));
        $this->assertFalse(TteNames::matches('Dr.', 'Ir.'));
    }

    public function test_pdf_upload_checks(): void
    {
        $max = 10 * 1024 * 1024;

        $this->assertSame(TtePdf::OK, TtePdf::check("%PDF-1.7\n...", $max));
        $this->assertSame(TtePdf::OK, TtePdf::check("\xEF\xBB\xBF%PDF-1.4 ...", $max), 'header within the first 1024 bytes');
        $this->assertSame(TtePdf::EMPTY, TtePdf::check('', $max));
        $this->assertSame(TtePdf::NOT_PDF, TtePdf::check("PK\x03\x04 a zip", $max));
        $this->assertSame(TtePdf::NOT_PDF, TtePdf::check(str_repeat(' ', 1100).'%PDF-1.4', $max));
        $this->assertSame(TtePdf::TOO_LARGE, TtePdf::check('%PDF-'.str_repeat('a', 20), 10));
    }

    public function test_encrypted_pdf_is_recognized(): void
    {
        $this->assertTrue(TtePdf::looksEncrypted("%PDF-1.6\ntrailer << /Root 1 0 R /Encrypt 5 0 R >>"));
        $this->assertFalse(TtePdf::looksEncrypted("%PDF-1.6\ntrailer << /Root 1 0 R >>"));
    }

    public function test_raw_body_needs_a_content_length_within_the_limit(): void
    {
        $this->assertSame(TtePdf::OK, TtePdf::rawLength('2048', 4096));
        $this->assertSame(TtePdf::LENGTH_REQUIRED, TtePdf::rawLength(null, 4096), 'chunked upload without a length');
        $this->assertSame(TtePdf::LENGTH_REQUIRED, TtePdf::rawLength('abc', 4096));
        $this->assertSame(TtePdf::LENGTH_REQUIRED, TtePdf::rawLength('-5', 4096));
        $this->assertSame(TtePdf::TOO_LARGE, TtePdf::rawLength('4097', 4096));
    }

    public function test_password_must_be_a_short_string(): void
    {
        $this->assertSame(['valid' => true, 'value' => null], TtePdf::password(null));
        $this->assertSame(['valid' => true, 'value' => null], TtePdf::password(''));
        $this->assertSame(['valid' => true, 'value' => 'rahasia'], TtePdf::password('rahasia'));
        $this->assertSame(['valid' => false, 'value' => null], TtePdf::password(['rahasia']));
        $this->assertSame(['valid' => false, 'value' => null], TtePdf::password(1234));
        $this->assertSame(['valid' => false, 'value' => null], TtePdf::password(str_repeat('a', 257)));
    }
}
