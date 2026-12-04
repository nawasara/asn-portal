<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Support;

/**
 * Daftar client Keycloak yang boleh memanggil sebuah grup rute, dibaca dari
 * env berupa satu nilai atau daftar dipisah koma.
 */
final class ClientList
{
    /**
     * @return list<string> client id unik, tanpa spasi dan tanpa entri kosong
     */
    public static function parse(?string $raw): array
    {
        $items = array_map('trim', explode(',', (string) $raw));

        return array_values(array_unique(array_filter($items, static fn (string $c): bool => $c !== '')));
    }

    /**
     * Argumen untuk `api.client:<argumen>`. Kosong berarti middleware menolak
     * semua permintaan (portal yang belum dikonfigurasi harus tertutup).
     */
    public static function middlewareArgument(?string $raw): string
    {
        return implode(',', self::parse($raw));
    }
}
