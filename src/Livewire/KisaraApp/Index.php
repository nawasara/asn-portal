<?php

namespace Nawasara\AsnPortal\Livewire\KisaraApp;

use Livewire\Component;

/**
 * Aplikasi Kisara: page shell only. The settings form, the announcements
 * list, its compose modal and the usage summary are their own components
 * (AGENTS 1b).
 */
class Index extends Component
{
    public function mount(): void
    {
        $this->authorize('kisara-app.manage');
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.kisara-app.index')
            ->layout('nawasara-ui::components.layouts.app');
    }
}
