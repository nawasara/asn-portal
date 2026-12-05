<?php

namespace Nawasara\AsnPortal\Livewire\KisaraApp\Section;

use Livewire\Attributes\Computed;
use Livewire\Component;
use Nawasara\AsnPortal\Services\KisaraApp\UsageSummary;

/**
 * Usage of the Kisara mobile app as counts only (FR-21): phones, active ASN,
 * notifications of the last 7 days. Cached 10 minutes; no per-ASN rows.
 */
class Usage extends Component
{
    public function mount(): void
    {
        $this->authorize('kisara-app.manage');
    }

    #[Computed]
    public function summary(): array
    {
        return app(UsageSummary::class)->get();
    }

    public function refreshData(): void
    {
        $this->authorize('kisara-app.manage');
        app(UsageSummary::class)->refresh();
        unset($this->summary);
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.kisara-app.section.usage');
    }
}
