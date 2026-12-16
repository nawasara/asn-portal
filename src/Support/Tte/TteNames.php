<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Compares an ASN's name with the commonName of a TTE certificate (FR-36:
 * recording the ASN's own certificate end date).
 *
 * Names in Keycloak and on certificates differ in case, punctuation and
 * academic or religious titles ("Dr. H. Andi Contoh, S.Kom., M.T." vs
 * "ANDI CONTOH"). normalize() drops those: everything after the first comma
 * (degrees follow a comma in Indonesian usage), known prefix titles at the
 * start, and dotted degree tokens at the end (S.Kom, M.Si, A.Md). A
 * shortened first name like "Muh." stays: it has no inner dot. Matching is
 * equality after normalizing, never a partial match, so a near name never
 * records someone else's certificate.
 */
final class TteNames
{
    private const PREFIX_TITLES = ['dr', 'drs', 'dra', 'drg', 'ir', 'h', 'hj', 'prof', 'kh', 'ns', 'apt', 'hc'];

    public static function normalize(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $comma = mb_strpos($name, ',');
        if ($comma !== false) {
            $name = mb_substr($name, 0, $comma);
        }

        $tokens = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        while ($tokens !== [] && in_array(rtrim($tokens[0], '.'), self::PREFIX_TITLES, true)) {
            array_shift($tokens);
        }
        while ($tokens !== [] && preg_match('/^[a-z]{1,3}(\.[a-z]{1,4})+\.?$/u', end($tokens)) === 1) {
            array_pop($tokens);
        }

        $clean = [];
        foreach ($tokens as $token) {
            $token = preg_replace('/[^\p{L}\p{N}]+/u', '', $token) ?? '';
            if ($token !== '') {
                $clean[] = $token;
            }
        }

        return implode(' ', $clean);
    }

    public static function matches(string $a, string $b): bool
    {
        $a = self::normalize($a);

        return $a !== '' && $a === self::normalize($b);
    }
}
