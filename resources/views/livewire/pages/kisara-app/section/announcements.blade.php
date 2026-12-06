{{-- Block form on purpose: the inline form mixed with the block below makes Blade swallow the HTML in between as PHP. --}}
@php
    $pending = collect($this->announcements->items())->contains(fn ($a) => in_array($a->status, ['queued', 'sending'], true));
@endphp
<div class="mb-8" @if ($pending) wire:poll.10s="refreshRows" @endif>
    <x-nawasara-ui::page-header title="Pengumuman"
        description="Kabar dari Diskominfo ke kotak kabar aplikasi Kisara, dengan push ke HP yang menyalakan sakelar Pengumuman."
        :count="$this->announcements->total()">
        <x-nawasara-ui::button color="primary" permission="kisara-app.manage"
            x-on:click="$dispatch('kisara-announcement-compose')">Tulis Pengumuman</x-nawasara-ui::button>
    </x-nawasara-ui::page-header>

    @if ($this->announcements->total() === 0)
        <x-nawasara-ui::empty-state icon="lucide-megaphone" title="Belum ada pengumuman"
            description="Pengumuman yang dikirim tampil di sini beserta sasaran, status, dan jumlah penerimanya." />
    @else
        <x-nawasara-ui::table :headers="['Judul', 'Sasaran', 'Status', 'Penerima', 'Dikirim', '']" stickyLast>
            <x-slot:table>
                @foreach ($this->announcements as $a)
                    @php
                        $badge = \Nawasara\AsnPortal\Support\KisaraAppAnnouncement::statusBadge($a->status);
                        $items = \Nawasara\AsnPortal\Support\KisaraAppAnnouncement::canWithdraw($a->status)
                            ? [['type' => 'click', 'label' => 'Tarik', 'wire:click' => 'openWithdraw('.$a->id.')',
                                'modal' => 'kisara-announcement-withdraw', 'icon' => 'lucide-undo-2', 'permission' => 'kisara-app.manage']]
                            : [];
                    @endphp
                    <tr wire:key="announcement-{{ $a->id }}">
                        <td class="px-4 py-3 text-sm">
                            <div class="font-medium text-neutral-800 dark:text-neutral-100">{{ $a->title }}</div>
                            <div class="line-clamp-2 max-w-md text-xs text-neutral-500 dark:text-neutral-400">{{ $a->body }}</div>
                        </td>
                        <td class="px-4 py-3 text-sm text-neutral-700 dark:text-neutral-200">
                            {{ \Nawasara\AsnPortal\Support\KisaraAppAnnouncement::targetLabel($a->target, $this->opdNames[$a->target_opd_id] ?? null) }}
                        </td>
                        <td class="px-4 py-3 text-sm">
                            <x-nawasara-ui::badge :color="$badge['color']">{{ $badge['label'] }}</x-nawasara-ui::badge>
                            @if ($a->withdrawn_at)
                                <div class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">{{ $a->withdrawn_at->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}: {{ $a->withdraw_reason }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-sm tabular-nums text-neutral-700 dark:text-neutral-200">{{ number_format($a->recipient_count, 0, ',', '.') }}</td>
                        <td class="px-4 py-3 text-sm">
                            <div class="text-neutral-700 dark:text-neutral-200">{{ $this->senders[$a->sent_by] ?? '-' }}</div>
                            <div class="text-xs text-neutral-500 dark:text-neutral-400">{{ $a->created_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') }}</div>
                        </td>
                        <td class="px-4 py-3 text-right">
                            @if ($items !== [])
                                <x-nawasara-ui::dropdown-menu-action :id="'announcement-'.$a->id" :items="$items" />
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-slot:table>
        </x-nawasara-ui::table>

        <div class="mt-4">{{ $this->announcements->links() }}</div>
    @endif

    <x-nawasara-ui::modal id="kisara-announcement-withdraw" title="Tarik Pengumuman" maxWidth="lg">
        <div class="space-y-4">
            @if ($this->withdrawing)
                <p class="text-sm text-neutral-700 dark:text-neutral-200">
                    <span class="font-medium">{{ $this->withdrawing->title }}</span> akan dihapus dari kotak kabar
                    {{ number_format($this->withdrawing->recipient_count, 0, ',', '.') }} penerima.
                </p>
            @endif
            <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-700/50 dark:bg-amber-900/30 dark:text-amber-200">
                Push yang sudah tampil di HP tidak dapat ditarik. Yang dihapus hanya isinya di kotak kabar aplikasi.
            </div>
            <div>
                <x-nawasara-ui::form.textarea label="Alasan Penarikan" wire:model="reason" :rows="2" maxlength="200"
                    hint="Wajib, paling banyak 200 karakter. Tercatat di audit." />
                @error('reason') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        <x-slot:footer>
            <x-nawasara-ui::button color="neutral" x-on:click="$dispatch('close-modal', 'kisara-announcement-withdraw')">Batal</x-nawasara-ui::button>
            <x-nawasara-ui::button color="danger" wire:click="withdraw" wire:loading.attr="disabled" wire:target="withdraw">Tarik</x-nawasara-ui::button>
        </x-slot:footer>
    </x-nawasara-ui::modal>
</div>
