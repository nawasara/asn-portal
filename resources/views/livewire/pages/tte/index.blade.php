<div>
    <x-slot name="breadcrumb">
        <livewire:nawasara-ui.shared-components.breadcrumb
            :items="[['label' => 'Portal ASN', 'url' => '#'], ['label' => 'Cek TTE']]" />
    </x-slot>

    <x-nawasara-ui::page.container>
        <livewire:nawasara-asn-portal.tte.section.verify />
        <livewire:nawasara-asn-portal.tte.section.status-check />
        <livewire:nawasara-asn-portal.tte.section.usage />
    </x-nawasara-ui::page.container>
</div>
