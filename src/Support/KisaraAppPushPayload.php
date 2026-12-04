<?php

namespace Nawasara\AsnPortal\Support;

/**
 * The `data` block of a Kisara Mobile push. Carries what the app needs to
 * open a screen and nothing else: no names, no message text (NFR-S05).
 * FCM rejects non-string values, so everything is cast.
 */
final class KisaraAppPushPayload
{
    /**
     * @return array{type: string, id: string}
     */
    public static function visible(string $type, ?string $id, string $fallbackId): array
    {
        $id = $id !== null && $id !== '' ? $id : $fallbackId;

        return ['type' => $type, 'id' => $id];
    }

    /**
     * Data-only message (no visible notification). Values are cast to string
     * and non-scalars dropped.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function dataOnly(string $type, array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_scalar($value)) {
                $out[(string) $key] = (string) $value;
            }
        }
        $out['type'] = $type;

        return $out;
    }
}
