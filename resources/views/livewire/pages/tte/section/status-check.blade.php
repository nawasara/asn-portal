<div class="mb-8">
    <x-nawasara-ui::page-header title="Status Akun TTE"
        description="Cek status akun TTE seseorang dengan NIK atau email. Setiap cek tercatat di audit (siapa, kapan, NIK/email tersamar, hasil)." />

    <form wire:submit="check" class="space-y-4 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
        <div>
            <x-nawasara-ui::form.input type="text" label="NIK Atau Email" wire:model="identity" autocomplete="off" maxlength="254" />
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">NIK 16 angka, atau alamat email yang didaftarkan ke BSrE. Paling banyak {{ \Nawasara\AsnPortal\Livewire\Tte\Section\StatusCheck::PER_HOUR }} cek per jam.</p>
            @error('identity') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>
        <div class="flex justify-end">
            <x-nawasara-ui::button type="submit" color="primary" wire:loading.attr="disabled" wire:target="check">Cek Status</x-nawasara-ui::button>
        </div>
    </form>

    @if ($failure)
        <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-700/50 dark:bg-amber-900/30 dark:text-amber-200">{{ $failure }}</div>
    @endif

    @if ($result)
        <div class="mt-4 flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
            <span class="text-sm text-neutral-700 dark:text-neutral-200">{{ $result['masked_identity'] }}</span>
            <x-nawasara-ui::badge :color="\Nawasara\AsnPortal\Support\Tte\TteLabels::color($result['status'])">{{ \Nawasara\AsnPortal\Support\Tte\TteLabels::status($result['status']) }}</x-nawasara-ui::badge>
            @if ($result['valid_until'] ?? null)
                <span class="text-sm text-neutral-700 dark:text-neutral-200">Berlaku sampai {{ \Carbon\Carbon::parse($result['valid_until'])->locale('id')->translatedFormat('j M Y') }}</span>
            @endif
            @if ($result['message'])
                <span class="text-xs text-neutral-500 dark:text-neutral-400">{{ $result['message'] }}</span>
            @endif
        </div>
    @endif

    <h3 class="mb-2 mt-6 text-sm font-semibold text-neutral-800 dark:text-neutral-100">Cek terakhir (audit)</h3>
    @if (count($this->recent) === 0)
        <x-nawasara-ui::empty-state icon="lucide-history" title="Belum ada cek status"
            description="Cek status dari halaman ini akan tercatat di sini." />
    @else
        <x-nawasara-ui::table :headers="['Waktu', 'Admin', 'NIK/email', 'Hasil']">
            <x-slot:table>
                @foreach ($this->recent as $i => $row)
                    <tr wire:key="tte-audit-{{ $i }}">
                        <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">{{ $row['at'] }} WIB</td>
                        <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">{{ $row['actor'] }}</td>
                        <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">{{ $row['masked_identity'] }}</td>
                        <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">{{ \Nawasara\AsnPortal\Support\Tte\TteLabels::status($row['result']) }}</td>
                    </tr>
                @endforeach
            </x-slot:table>
        </x-nawasara-ui::table>
    @endif
</div>
