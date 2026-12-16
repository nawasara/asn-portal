<?php

namespace Nawasara\AsnPortal\Livewire\Tte\Section;

use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Services\Tte\TteUsage;

/**
 * Cek TTE use from the app (FR-38): checks per day, conclusion and status
 * distribution, and whether the Esign Client answers. Totals only.
 */
class Usage extends Component
{
    public const CONNECTIVITY_CACHE_KEY = 'nawasara-asn-portal:tte-connectivity';

    public const CONNECTIVITY_TTL = 300;

    /** False until the browser asks (wire:init), so the page renders without waiting for the probe. */
    public bool $connectivityRequested = false;

    /** Every request, not only the first render. */
    public function boot(): void
    {
        $this->authorize('asn-portal.tte.check');
    }

    public function loadConnectivity(): void
    {
        $this->connectivityRequested = true;
    }

    #[Computed]
    public function summary(): array
    {
        return app(TteUsage::class)->summary();
    }

    /** @return array{success: bool, message: string, checked_at: int}|null null until requested */
    #[Computed]
    public function connectivity(): ?array
    {
        if (! $this->connectivityRequested) {
            return null;
        }

        return Cache::remember(self::CONNECTIVITY_CACHE_KEY, self::CONNECTIVITY_TTL, fn () => app(EsignClient::class)->testConnection() + ['checked_at' => time()]);
    }

    public function refreshData(): void
    {
        app(TteUsage::class)->refresh();
        Cache::forget(self::CONNECTIVITY_CACHE_KEY);
        unset($this->summary, $this->connectivity);
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.tte.section.usage');
    }
}
