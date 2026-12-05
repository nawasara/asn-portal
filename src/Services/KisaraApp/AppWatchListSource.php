<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Models\KisaraApp\NotificationPreference;
use Nawasara\AsnPortal\Support\AppWatchList;

/**
 * Loads the inputs of AppWatchList::build() in bulk (a handful of queries,
 * not one per mailbox): active devices, cPanel links, registry email assets
 * and the mail.new switches that are off. Link and registry sources are the
 * same as MailboxHolders (soft dependencies); the decision itself is pure and
 * lists personal mailboxes only (see AppWatchList).
 */
class AppWatchListSource
{
    /** @return list<string> */
    public function mailboxes(): array
    {
        $started = microtime(true);

        $devices = Device::query()
            ->whereNull('revoked_at')
            ->select('sub', 'nip')->distinct()->get()
            ->map(fn ($d) => ['sub' => (string) $d->sub, 'nip' => $d->nip === null ? null : (string) $d->nip])
            ->all();

        if ($devices === []) {
            return [];
        }

        $nips = array_values(array_unique(array_filter(array_map(fn ($d) => $d['nip'], $devices))));
        $subs = array_values(array_unique(array_map(fn ($d) => $d['sub'], $devices)));

        $list = AppWatchList::build(
            $devices,
            $this->linkedNips($nips),
            $this->registryMailboxes(),
            $this->disabledMailTopics($subs),
        );

        Log::info('kisara_app.app_watch_list', [
            'mailboxes' => count($list),
            'devices' => count($devices),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return $list;
    }

    /**
     * Every link of each mailbox that one of these NIPs is linked to: the
     * full holder list is needed to tell personal from shared.
     *
     * @param  list<string>  $nips
     * @return array<string, list<string>>  mailbox => NIPs
     */
    private function linkedNips(array $nips): array
    {
        if ($nips === [] || ! class_exists(\Nawasara\Whm\Models\WhmMailboxLink::class)) {
            return [];
        }

        $mailboxes = [];
        foreach (array_chunk($nips, 500) as $chunk) {
            foreach (\Nawasara\Whm\Models\WhmMailboxLink::query()->whereIn('subject', $chunk)->pluck('mailbox') as $mailbox) {
                $mailboxes[(string) $mailbox] = true;
            }
        }

        $out = [];
        foreach (array_chunk(array_keys($mailboxes), 500) as $chunk) {
            foreach (\Nawasara\Whm\Models\WhmMailboxLink::query()->whereIn('mailbox', $chunk)->get(['mailbox', 'subject']) as $link) {
                $out[strtolower((string) $link->mailbox)][] = (string) $link->subject;
            }
        }

        return $out;
    }

    /** @return list<string>  addresses of active registry email assets */
    private function registryMailboxes(): array
    {
        if (! class_exists(\Nawasara\Registry\Models\Asset::class)) {
            return [];
        }

        return \Nawasara\Registry\Models\Asset::query()
            ->where('type', 'email')
            ->where('status', 'active')
            ->pluck('identifier')
            ->map(fn ($i) => strtolower((string) $i))
            ->all();
    }

    /**
     * @param  list<string>  $subs
     * @return array<string, list<string>>  sub => topic keys that are off
     */
    private function disabledMailTopics(array $subs): array
    {
        $out = [];
        foreach (array_chunk($subs, 500) as $chunk) {
            $rows = NotificationPreference::query()
                ->whereIn('sub', $chunk)
                ->where('key', 'like', NotificationTopics::MAIL_NEW.':%')
                ->where('enabled', false)
                ->get(['sub', 'key']);
            foreach ($rows as $row) {
                $out[(string) $row->sub][] = (string) $row->key;
            }
        }

        return $out;
    }
}
