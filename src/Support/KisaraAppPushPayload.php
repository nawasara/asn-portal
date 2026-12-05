<?php

namespace Nawasara\AsnPortal\Support;

/**
 * What a Kisara Mobile push carries to FCM. Only what the app needs to open
 * a screen: no email address, no NIP, no message text (NFR-S05). FCM
 * rejects non-string values, so everything is cast.
 *
 * forNotification() is the last check before FCM: a title, body or data
 * value that still holds an email address or an 18-digit run (NIP shape)
 * is replaced, so a future notice cannot leak by mistake. The inbox row is
 * not touched; it is read over the token-protected API.
 */
final class KisaraAppPushPayload
{
    public const FALLBACK_TITLE = 'Kisara';

    public const FALLBACK_BODY = 'Buka aplikasi Kisara untuk melihat kabar ini.';

    /** An `@` (email address) or 18 digits in a row (NIP shape). */
    private const PERSONAL_DATA = '/@|\d{18}/';

    public static function hasPersonalData(string $value): bool
    {
        return preg_match(self::PERSONAL_DATA, $value) === 1;
    }

    /**
     * Push `type` for a topic: the part before `:`, so `mail.new:<address>`
     * goes out as `mail.new`.
     */
    public static function pushType(string $topic): string
    {
        $colon = strpos($topic, ':');

        return $colon === false ? $topic : substr($topic, 0, $colon);
    }

    /**
     * @return array{type: string, id: string}
     */
    public static function visible(string $type, ?string $id, string $fallbackId): array
    {
        $id = $id !== null && $id !== '' ? $id : $fallbackId;

        return ['type' => $type, 'id' => $id];
    }

    /**
     * The visible push for a notice. `id` is `$data['id']` when it is safe,
     * else the inbox row id. `scrubbed` tells the caller something was
     * replaced (worth a warning: the sender of that notice needs fixing).
     *
     * @param  array<string, mixed>  $data
     * @return array{title: string, body: string, data: array{type: string, id: string}, scrubbed: bool}
     */
    public static function forNotification(string $topic, string $title, string $body, array $data, string $rowId): array
    {
        $scrubbed = false;

        if (self::hasPersonalData($title)) {
            $title = self::FALLBACK_TITLE;
            $scrubbed = true;
        }
        if (self::hasPersonalData($body)) {
            $body = self::FALLBACK_BODY;
            $scrubbed = true;
        }

        $id = isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;
        if ($id !== null && self::hasPersonalData($id)) {
            $id = null;
            $scrubbed = true;
        }

        return [
            'title' => $title,
            'body' => $body,
            'data' => self::visible(self::pushType($topic), $id, $rowId),
            'scrubbed' => $scrubbed,
        ];
    }

    /**
     * Data-only message (no visible notification). Values are cast to string;
     * non-scalars and values holding personal data are dropped.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public static function dataOnly(string $type, array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_scalar($value) && ! self::hasPersonalData((string) $value)) {
                $out[(string) $key] = (string) $value;
            }
        }
        $out['type'] = $type;

        return $out;
    }
}
