<?php

namespace Nawasara\AsnPortal\Livewire\Tte;

use Livewire\Component;

/**
 * Cek TTE (FR-38, D-24): page shell only. Document verification, account
 * status check and usage are their own components (AGENTS 1b).
 */
class Index extends Component
{
    public function mount(): void
    {
        $this->authorize('asn-portal.tte.check');
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.tte.index')
            ->layout('nawasara-ui::components.layouts.app');
    }
}
