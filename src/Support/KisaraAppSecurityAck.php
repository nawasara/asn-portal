<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Input rules of POST /kisara-app/notifications/{id}/ack: the ASN's answer
 * to a security notice. Pure, no framework.
 */
final class KisaraAppSecurityAck
{
    public const MINE = 'mine';

    public const NOT_MINE = 'not_mine';

    public const ANSWERS = [self::MINE, self::NOT_MINE];

    /** Only security notices ask "was this you?". */
    public static function ackable(string $type): bool
    {
        return str_starts_with($type, 'security.') && strlen($type) > strlen('security.');
    }

    /**
     * Unknown fields are rejected, not ignored: an app sending a misspelt
     * field would believe it was stored.
     *
     * @param  array<int|string, mixed>  $input
     * @return array{code: string, message: string}|null  first error, or null when valid
     */
    public static function validate(array $input): ?array
    {
        foreach (array_keys($input) as $key) {
            if ($key !== 'answer') {
                return ['code' => 'unknown_field', 'message' => 'Isian tidak dikenal.'];
            }
        }

        if (! in_array($input['answer'] ?? null, self::ANSWERS, true)) {
            return ['code' => 'invalid_answer', 'message' => 'Jawaban harus mine atau not_mine.'];
        }

        return null;
    }
}
