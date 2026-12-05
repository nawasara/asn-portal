<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;

/**
 * Who an announcement reaches, as Keycloak subs (the inbox key).
 *
 *   all  every enabled account of the employee realm whose username is a
 *        NIP (the same "is an ASN" rule as /me), from the synced
 *        nawasara_keycloak_users mirror: ~12k rows, no Keycloak call
 *   opd  those accounts whose SIMAS profile (registry, status ok) sits in
 *        the OPD; same source as the registry's OpdEmployeeDirectory
 *   pic  every user who is PIC (any role) of an active registry asset, the
 *        same rule as `is_pic` on /me and the pic.alert recipients
 *
 * Read in keyset pages (`id > cursor`, BATCH rows) so the send job never
 * holds the whole list and can resume after the last stored page. The
 * registry is optional: without its tables OPD and PIC reach nobody and
 * the form does not offer them.
 */
class AnnouncementAudience
{
    private const NIP_PATTERN = '^[0-9]{18}$';

    /** @return array{cursor: int, subs: list<string>}|null  next page after `$after`, null when there is none */
    public function chunk(string $target, ?int $opdId, int $after, int $size = Rules::BATCH): ?array
    {
        $query = $this->query($target, $opdId);
        if ($query === null) {
            return null;
        }

        [$key, $sub] = $this->columns($target);
        $rows = $query->where($key, '>', $after)->orderBy($key)->limit($size)->get([$key.' as k', $sub.' as s']);

        if ($rows->isEmpty()) {
            return null;
        }

        return [
            'cursor' => (int) $rows->last()->k,
            'subs' => $rows->pluck('s')->map(fn ($s) => (string) $s)->filter(fn ($s) => $s !== '')->values()->all(),
        ];
    }

    /** How many accounts the target reaches now (shown before sending). */
    public function count(string $target, ?int $opdId): int
    {
        return $this->query($target, $opdId)?->count() ?? 0;
    }

    /** @return array<string, string>  targets this install can serve => label */
    public function targetOptions(): array
    {
        $out = [Rules::TARGET_ALL => Rules::targetLabel(Rules::TARGET_ALL, null)];

        if ($this->hasOpdSource()) {
            $out[Rules::TARGET_OPD] = 'OPD tertentu';
        }
        if ($this->hasPicSource()) {
            $out[Rules::TARGET_PIC] = Rules::targetLabel(Rules::TARGET_PIC, null);
        }

        return $out;
    }

    /** @return array<int, string>  registry OPD id => name; empty without the registry */
    public function opdOptions(): array
    {
        if (! $this->hasOpdSource()) {
            return [];
        }

        return DB::table('nawasara_registry_opd')->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    private function query(string $target, ?int $opdId): ?Builder
    {
        return match ($target) {
            Rules::TARGET_ALL => $this->accounts(),
            Rules::TARGET_OPD => $opdId !== null && $this->hasOpdSource()
                ? $this->accounts()
                    ->join('nawasara_registry_simas_profiles as p', 'p.nip', '=', 'k.username')
                    ->where('p.simas_opd_id', $opdId)
                    ->where('p.status', 'ok')
                : null,
            Rules::TARGET_PIC => $this->hasPicSource()
                ? DB::table('users as u')
                    ->whereNotNull('u.keycloak_id')
                    ->whereExists(fn ($q) => $q->selectRaw('1')
                        ->from('nawasara_registry_asset_assignments as a')
                        ->join('nawasara_registry_assets as s', 's.id', '=', 'a.asset_id')
                        ->whereColumn('a.user_id', 'u.id')
                        ->where('s.status', 'active'))
                : null,
            default => null,
        };
    }

    private function accounts(): Builder
    {
        return DB::table('nawasara_keycloak_users as k')
            ->where('k.enabled', true)
            ->whereRaw('k.username REGEXP ?', [self::NIP_PATTERN]);
    }

    /** @return array{0: string, 1: string}  keyset column, sub column */
    private function columns(string $target): array
    {
        return $target === Rules::TARGET_PIC ? ['u.id', 'u.keycloak_id'] : ['k.id', 'k.user_id'];
    }

    private function hasOpdSource(): bool
    {
        return Schema::hasTable('nawasara_registry_opd') && Schema::hasTable('nawasara_registry_simas_profiles');
    }

    private function hasPicSource(): bool
    {
        return Schema::hasTable('nawasara_registry_asset_assignments') && Schema::hasTable('nawasara_registry_assets')
            && Schema::hasColumn('users', 'keycloak_id');
    }
}
