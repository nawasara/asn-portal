<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Nawasara\AsnPortal\Models\KisaraApp\Device;

/**
 * Every person who holds a mailbox, seen from the mailbox side. The reverse
 * of MailboxDirectory::forUser, from the same two sources:
 *
 *   - cPanel External Authentication links (nawasara/whm): subject is a NIP,
 *     and a mailbox linked to several NIPs is shared by them all
 *   - registry PIC assignments of active `email` assets (nawasara/registry),
 *     which carry the Keycloak `sub` directly
 *
 * Only people with an active Kisara app device matter for a push, and a
 * device row already holds both `sub` and `nip`, so a NIP link resolves to
 * a `sub` without a Keycloak call. Both sources are soft dependencies.
 */
class MailboxHolders
{
    /**
     * @return list<string>|null  subs of holders with an active device; null when nobody and no registry entry knows the mailbox
     */
    public function withDevices(string $address): ?array
    {
        $address = strtolower(trim($address));

        $nips = $this->linkedNips($address);
        $registry = $this->registryHolders($address);

        if ($nips === [] && $registry === null) {
            return null;
        }

        $subs = Device::query()
            ->whereNull('revoked_at')
            ->where(function ($q) use ($nips, $registry) {
                if ($nips !== []) {
                    $q->orWhereIn('nip', $nips);
                }
                if ($registry !== null && $registry !== []) {
                    $q->orWhereIn('sub', $registry);
                }
                if ($nips === [] && ($registry === null || $registry === [])) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->distinct()
            ->pluck('sub')
            ->all();

        return array_values(array_unique(array_map('strval', $subs)));
    }

    /** @return list<string> NIPs linked to the mailbox in cPanel */
    private function linkedNips(string $address): array
    {
        if (! class_exists(\Nawasara\Whm\Models\WhmMailboxLink::class)) {
            return [];
        }

        return \Nawasara\Whm\Models\WhmMailboxLink::query()
            ->whereRaw('lower(mailbox) = ?', [$address])
            ->pluck('subject')
            ->map(fn ($s) => (string) $s)
            ->unique()->values()->all();
    }

    /** @return list<string>|null  Keycloak subs assigned to the active registry asset; null when there is no such asset */
    private function registryHolders(string $address): ?array
    {
        if (! class_exists(\Nawasara\Registry\Models\Asset::class)) {
            return null;
        }

        $assets = \Nawasara\Registry\Models\Asset::query()
            ->where('type', 'email')
            ->where('status', 'active')
            ->whereRaw('lower(identifier) = ?', [$address])
            ->with('assignments.user')
            ->get();

        if ($assets->isEmpty()) {
            return null;
        }

        return $assets->flatMap(fn ($a) => $a->assignments->map(fn ($as) => $as->user?->keycloak_id))
            ->filter(fn ($s) => is_string($s) && $s !== '')
            ->unique()->values()->all();
    }
}
