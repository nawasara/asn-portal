<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Nawasara\AsnPortal\Support\KisaraAppDirectory as Rules;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\Keycloak\Models\KeycloakUser;

/**
 * Reads the "Direktori SIMAS" for the Kisara app (FR-28): the Keycloak
 * account mirror (nawasara_keycloak_users) joined to the SIMAS profiles and
 * OPDs of nawasara/registry: the same source and the same base rule
 * (enabled 18-digit NIP accounts, SimasDirectory::asnQuery) as the
 * Direktori SIMAS tab of Data Pegawai.
 *
 * Never listed: disabled accounts, accounts whose username is not a NIP
 * (admins, service accounts, the store reviewer), and the reviewer's
 * stand-in NIP. Registry is a soft dependency of this package: without it
 * the directory is empty.
 *
 * Volume (Dec 2026): ~11.8k accounts. A NIP search is a username prefix
 * (username index, < 1 ms), an OPD page starts from the OPD code and its
 * profiles (< 2 ms), a detail is a primary-key lookup. A text search is
 * `LIKE %word%` over name, jabatan and OPD, which no B-tree index serves: it
 * joins and filters the whole directory, ~100 ms on 12k rows (EXPLAIN in
 * the T-67 PR), bounded by the 30-per-minute limit. The unfiltered initial
 * list costs the same plus a sort and is identical for everyone, so its
 * pages are cached for ten minutes.
 */
class DirectorySearch
{
    public const OPDS_CACHE_KEY = 'nawasara-asn-portal:kisara-app:directory-opds';

    public const OPDS_CACHE_SECONDS = 3600;

    public const INITIAL_LIST_CACHE_SECONDS = 600;

    /**
     * @param  array{kind: string, terms: list<string>}  $query  from Rules::parseQuery
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function search(array $query, ?string $opdCode, int $page): array
    {
        $key = Rules::initialListCacheKey($query, $opdCode, $page);
        if ($key !== null) {
            // Same for every ASN; ten minutes stale at most, the source itself
            // is refreshed hourly. Only list fields are cached.
            return Cache::remember($key, self::INITIAL_LIST_CACHE_SECONDS, function () use ($query, $page): array {
                $result = $this->query($query, null, $page);

                return ['rows' => array_map(Rules::listFields(...), $result['rows']), 'has_more' => $result['has_more']];
            });
        }

        return $this->query($query, $opdCode, $page);
    }

    /**
     * @param  array{kind: string, terms: list<string>}  $query
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    private function query(array $query, ?string $opdCode, int $page): array
    {
        $base = $this->base();
        if ($base === null) {
            return ['rows' => [], 'has_more' => false];
        }

        if ($opdCode !== null) {
            $base->where('o.code', $opdCode);
        }

        if ($query['kind'] === Rules::QUERY_NIP) {
            $base->where('nawasara_keycloak_users.username', 'like', Rules::prefixPattern($query['terms'][0]));
        } elseif ($query['kind'] === Rules::QUERY_TEXT) {
            foreach ($query['terms'] as $term) {
                $pattern = Rules::containsPattern($term);
                // Never the raw `attributes` JSON: searching it would let a
                // caller probe phone numbers and private emails.
                $base->where(fn (Builder $w) => $w->where('p.nama', 'like', $pattern)
                    ->orWhere('p.nama_jabatan', 'like', $pattern)
                    ->orWhere('o.name', 'like', $pattern)
                    ->orWhere('p.skpd', 'like', $pattern)
                    ->orWhere('nawasara_keycloak_users.first_name', 'like', $pattern)
                    ->orWhere('nawasara_keycloak_users.last_name', 'like', $pattern));
            }
        }

        if ($query['kind'] === Rules::QUERY_NONE) {
            // Initial list: per OPD, then by name; people without an OPD last.
            $base->orderByRaw('COALESCE(o.name, p.skpd) IS NULL')->orderByRaw('COALESCE(o.name, p.skpd)');
        }
        $base->orderByRaw("COALESCE(p.nama, CONCAT_WS(' ', nawasara_keycloak_users.first_name, nawasara_keycloak_users.last_name))")
            ->orderBy('nawasara_keycloak_users.id');

        $rows = $base->offset(Rules::offset($page))->limit(Rules::fetchSize())->get()
            ->map(fn ($r) => $r->getAttributes())
            ->all();

        return Rules::slice(array_values($rows));
    }

    /**
     * One listed person by internal row id; null when unknown or hidden.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $rowId): ?array
    {
        $row = $this->base()?->where('nawasara_keycloak_users.id', $rowId)->first();
        if ($row === null) {
            return null;
        }
        $row = $row->getAttributes();

        return Rules::isListedUsername((string) $row['username']) ? $row : null;
    }

    /**
     * OPDs that have at least one listed person, for the filter. Cached for
     * an hour: OPDs change a few times a year.
     *
     * @return list<array{id: string, name: string}>
     */
    public function opds(): array
    {
        return Cache::remember(self::OPDS_CACHE_KEY, self::OPDS_CACHE_SECONDS, function (): array {
            $base = $this->base();
            if ($base === null) {
                return [];
            }

            return $base->reorder()
                ->whereNotNull('o.code')
                ->select(['o.code', 'o.name'])
                ->distinct()
                ->orderBy('o.name')
                ->toBase()
                ->get()
                ->map(fn ($o) => ['id' => trim((string) $o->code), 'name' => trim((string) $o->name)])
                ->filter(fn (array $o) => $o['id'] !== '' && $o['name'] !== '')
                ->values()
                ->all();
        });
    }

    /** Listed accounts with their SIMAS profile and OPD; null without nawasara/registry. */
    private function base(): ?Builder
    {
        if (! class_exists(\Nawasara\Registry\Models\SimasProfile::class)) {
            return null;
        }

        // Same rule as SimasDirectory::asnQuery() (nawasara/registry), kept in
        // step by hand: resolving SimasDirectory builds the SIMAS Hebat client,
        // which reads three Vault credentials per request for nothing here.
        return KeycloakUser::query()
            ->where('nawasara_keycloak_users.enabled', true)
            ->whereRaw('LENGTH(nawasara_keycloak_users.username) = 18')
            ->whereRaw("nawasara_keycloak_users.username REGEXP '^[0-9]{18}$'")
            ->where('nawasara_keycloak_users.username', '<>', KisaraAppIdentity::REVIEWER_NIP)
            ->leftJoin('nawasara_registry_simas_profiles as p', 'p.nip', '=', 'nawasara_keycloak_users.username')
            ->leftJoin('nawasara_registry_opd as o', 'o.id', '=', 'p.simas_opd_id')
            // A row the app cannot name is a row it cannot show.
            ->whereRaw("COALESCE(NULLIF(TRIM(p.nama), ''), NULLIF(TRIM(CONCAT_WS(' ', nawasara_keycloak_users.first_name, nawasara_keycloak_users.last_name)), '')) IS NOT NULL")
            ->select([
                'nawasara_keycloak_users.id as kc_id', 'nawasara_keycloak_users.username', 'nawasara_keycloak_users.email',
                'nawasara_keycloak_users.first_name', 'nawasara_keycloak_users.last_name',
                'p.nama', 'p.nama_jabatan', 'p.unit', 'p.skpd', 'o.name as opd_name',
            ]);
    }
}
