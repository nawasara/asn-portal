<div>
    <x-slot name="breadcrumb">
        <livewire:nawasara-ui.shared-components.breadcrumb
            :items="[['label' => 'Portal ASN', 'url' => '#'], ['label' => 'Aplikasi Kisara']]" />
    </x-slot>

    <x-nawasara-ui::page.container>
        <livewire:nawasara-asn-portal.kisara-app.section.settings />
        <livewire:nawasara-asn-portal.kisara-app.section.usage />
    </x-nawasara-ui::page.container>
</div>
