<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Status of the ASN's own TTE account (FR-37): ask BSrE with each identity
 * in turn and keep the first answer that is not NOT_REGISTERED.
 *
 * An identity BSrE could not answer for is never read as "not registered":
 * when nothing registered was found and at least one answer was missing,
 * the whole lookup is unavailable, so the ASN is never told to register an
 * account they may already have.
 */
final class TteStatusLookup
{
    public const NOT_REGISTERED = 'NOT_REGISTERED';

    /**
     * Not a BSrE status: the ASN has no official address to ask with (D-26),
     * so BSrE was not called.
     */
    public const NO_OFFICIAL_EMAIL = 'NO_OFFICIAL_EMAIL';

    /**
     * Whether a result must not be shown because an identity source failed
     * (review S1): when the mailbox lookup failed, "not registered" and "no
     * official email" may only mean we never asked with the right address.
     * The caller answers 503 and stores nothing.
     *
     * @param  array<string, mixed>  $result  run()
     */
    public static function incomplete(array $result, bool $sourceFailed): bool
    {
        return $sourceFailed
            && ($result['outcome'] ?? null) === 'ok'
            && in_array($result['status'] ?? null, [self::NOT_REGISTERED, self::NO_OFFICIAL_EMAIL], true);
    }

    /**
     * @param  list<array{kind: string, value: string}>  $candidates  TteIdentity::ownCandidates()
     * @param  callable(string, string): array  $check  EsignClient::checkStatus()
     * @return array{outcome: 'unavailable'}|array{outcome: 'ok', status: string, matched_by: ?string, masked_identity: ?string, checked: array{emails: int}}
     */
    public static function run(array $candidates, callable $check): array
    {
        $checked = ['emails' => 0];
        if ($candidates === []) {
            return ['outcome' => 'ok', 'status' => self::NO_OFFICIAL_EMAIL, 'matched_by' => null, 'masked_identity' => null, 'checked' => $checked];
        }
        $missing = false;

        foreach ($candidates as $candidate) {
            $checked['emails']++;

            $answer = $check($candidate['kind'], $candidate['value']);
            if (($answer['outcome'] ?? null) !== 'ok') {
                $missing = true;

                continue;
            }
            if ($answer['status'] !== self::NOT_REGISTERED) {
                return [
                    'outcome' => 'ok',
                    'status' => $answer['status'],
                    'matched_by' => $candidate['kind'],
                    'masked_identity' => TteIdentity::mask($candidate['kind'], $candidate['value']),
                    'checked' => $checked,
                ];
            }
        }

        if ($missing) {
            return ['outcome' => 'unavailable'];
        }

        return ['outcome' => 'ok', 'status' => self::NOT_REGISTERED, 'matched_by' => null, 'masked_identity' => null, 'checked' => $checked];
    }
}
