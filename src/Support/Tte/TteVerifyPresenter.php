<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Turns a BSrE /api/v2/verify/pdf answer into the result the app and the
 * admin page show (FR-36). Allow-list: only the fields below leave, never
 * certificate ids, serial numbers or issuer chains.
 *
 * The signer's own certificate is the entry of `certificateDetails` whose
 * commonName equals the signer name; failing that, the one with
 * nonRepudiation (CA certificates carry keyCertSign instead); failing that,
 * the first entry (BSrE lists the signer first).
 */
final class TteVerifyPresenter
{
    /**
     * @param  array<string, mixed>  $body  decoded BSrE answer
     * @return array{conclusion: string, description: ?string, signature_count: int, signatures: list<array<string, mixed>>}
     */
    public static function present(array $body, \DateTimeImmutable $now): array
    {
        $signatures = [];
        foreach (self::signatureList($body) as $raw) {
            $signatures[] = self::signature($raw, $now);
        }

        // Oldest first; signatures without a date go last.
        usort($signatures, fn (array $a, array $b) => [$a['signed_at'] === null, $a['signed_at']] <=> [$b['signed_at'] === null, $b['signed_at']]);

        $count = $body['signatureCount'] ?? null;

        return [
            'conclusion' => TteValues::code($body['conclusion'] ?? null),
            'description' => TteValues::text($body['description'] ?? null),
            'signature_count' => is_int($count) && $count >= 0 ? $count : count($signatures),
            'signatures' => $signatures,
        ];
    }

    /**
     * End date of the ASN's own certificate, from the sound signatures
     * (integrity valid, trusted, not modified) whose signer certificate
     * name matches the ASN's name. The latest one when there are several.
     *
     * @param  array<string, mixed>  $body
     */
    public static function ownCertificateNotAfter(array $body, string $asnName): ?\DateTimeImmutable
    {
        $latest = null;
        foreach (self::signatureList($body) as $raw) {
            if (! TteValues::flag($raw['integrityValid'] ?? null) || ! TteValues::flag($raw['certificateTrusted'] ?? null) || ($raw['modified'] ?? true) !== false) {
                continue;
            }
            $certificate = self::signerCertificate($raw);
            $commonName = TteValues::text($certificate['commonName'] ?? null) ?? TteValues::text($raw['signerName'] ?? null);
            $notAfter = TteValues::date($certificate['notAfterDate'] ?? null);
            if ($commonName === null || $notAfter === null || ! TteNames::matches($asnName, $commonName)) {
                continue;
            }
            if ($latest === null || $notAfter > $latest) {
                $latest = $notAfter;
            }
        }

        return $latest;
    }

    /** @return list<array<string, mixed>> */
    private static function signatureList(array $body): array
    {
        $list = $body['signatureInformations'] ?? [];

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /** @param  array<string, mixed>  $raw */
    private static function signature(array $raw, \DateTimeImmutable $now): array
    {
        $certificate = self::signerCertificate($raw);
        $signedAt = TteValues::date($raw['signatureDate'] ?? null);
        $notAfter = TteValues::date($certificate['notAfterDate'] ?? null);
        $timestamp = is_array($raw['timestampInfomation'] ?? null) ? $raw['timestampInfomation'] : [];

        return [
            'signer_name' => TteValues::text($raw['signerName'] ?? null, 200),
            'signed_at' => TteValues::iso($signedAt),
            'reason' => TteValues::text($raw['reason'] ?? null, 300),
            'location' => TteValues::text($raw['location'] ?? null, 200),
            'integrity_valid' => TteValues::flag($raw['integrityValid'] ?? null),
            'certificate_trusted' => TteValues::flag($raw['certificateTrusted'] ?? null),
            'modified' => ($raw['modified'] ?? null) === true,
            'timestamp_by' => TteValues::text($timestamp['signerName'] ?? null, 200),
            'timestamped_at' => TteValues::iso(TteValues::date($timestamp['timestampDate'] ?? null)),
            'cert_not_before' => TteValues::iso(TteValues::date($certificate['notBeforeDate'] ?? null)),
            'cert_not_after' => TteValues::iso($notAfter),
            // FR-36: the certificate has ended since, but the signature was
            // made while it was still valid.
            'cert_expired_after_signing' => $signedAt !== null && $notAfter !== null && $notAfter < $now && $signedAt <= $notAfter,
        ];
    }

    /** @return array<string, mixed> */
    private static function signerCertificate(array $raw): array
    {
        $details = $raw['certificateDetails'] ?? [];
        $details = is_array($details) ? array_values(array_filter($details, 'is_array')) : [];
        if ($details === []) {
            return [];
        }

        $signer = TteValues::text($raw['signerName'] ?? null);
        foreach ($details as $certificate) {
            if ($signer !== null && TteValues::text($certificate['commonName'] ?? null) === $signer) {
                return $certificate;
            }
        }
        foreach ($details as $certificate) {
            if (is_array($certificate['keyUsages'] ?? null) && in_array('nonRepudiation', $certificate['keyUsages'], true)) {
                return $certificate;
            }
        }

        return $details[0];
    }
}
