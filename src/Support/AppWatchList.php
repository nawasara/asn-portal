<?php

namespace Nawasara\AsnPortal\Support;

use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;

/**
 * Pure rules of GET /mail-service/app-watch-list: the mailboxes Kisara Mail
 * should poll for new email because their owner uses the app.
 *
 * PERSONAL mailboxes only. Kisara Mail logs in to a mailbox with the master
 * password, and for a shared mailbox it does so only when a session of that
 * mailbox's holder has opened it, so every shared login leaves an "opened"
 * trace (Kisara Mail README, "Mailbox lain hanya diperiksa bila sesi ini
 * sudah membukanya"). An app-only holder has no such session, so a shared
 * mailbox is never listed. Personal follows MailboxDirectory: linked in
 * cPanel to exactly one NIP, and not a registry `email` asset.
 *
 * Listed when that one holder has an active app device and the holder's
 * `mail.new:<address>` switch is not off (absent row = default on). Addresses
 * only: never a sub, NIP or name.
 */
final class AppWatchList
{
    public const CACHE_SECONDS = 60;

    /**
     * @param  list<array{sub: string, nip: ?string}>  $devices  active devices
     * @param  array<string, list<string>>  $nipsByMailbox  ALL cPanel links of each mailbox: mailbox => NIPs
     * @param  list<string>  $registryMailboxes  addresses of active registry email assets (shared by definition)
     * @param  array<string, list<string>>  $disabledTopics  sub => topic keys whose switch is off
     * @return list<string>  sorted, unique, lowercase addresses
     */
    public static function build(array $devices, array $nipsByMailbox, array $registryMailboxes, array $disabledTopics): array
    {
        $subsByNip = [];
        foreach ($devices as $d) {
            if (is_string($d['nip'] ?? null) && $d['nip'] !== '') {
                $subsByNip[$d['nip']][$d['sub']] = true;
            }
        }

        $shared = array_flip(array_map(self::norm(...), $registryMailboxes));

        $links = [];
        foreach ($nipsByMailbox as $address => $nips) {
            foreach ($nips as $nip) {
                $links[self::norm((string) $address)][(string) $nip] = true;
            }
        }

        $out = [];
        foreach ($links as $address => $nips) {
            if (count($nips) !== 1 || isset($shared[$address])) {
                continue;
            }
            $topic = NotificationTopics::mailKey($address);
            foreach (array_keys($subsByNip[(string) array_key_first($nips)] ?? []) as $sub) {
                if (! in_array($topic, $disabledTopics[$sub] ?? [], true)) {
                    $out[] = $address;
                    break;
                }
            }
        }
        sort($out);

        return $out;
    }

    /**
     * @param  list<string>  $mailboxes
     * @return array{data: array{mailboxes: list<string>, generated_at: string}}
     */
    public static function response(array $mailboxes, string $generatedAt): array
    {
        return ['data' => ['mailboxes' => array_values($mailboxes), 'generated_at' => $generatedAt]];
    }

    private static function norm(string $address): string
    {
        return strtolower(trim($address));
    }
}
