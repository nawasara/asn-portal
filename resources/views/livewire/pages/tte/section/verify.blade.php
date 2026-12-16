@php
    $fmt = fn (?string $iso) => $iso === null ? '-' : \Carbon\Carbon::parse($iso)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y H:i').' WIB';
@endphp
<div class="mb-8">
    <x-nawasara-ui::page-header title="Cek Keaslian Dokumen TTE"
        description="Unggah PDF bertanda tangan elektronik untuk diperiksa ke BSrE lewat Esign Client. Berkas sementara dihapus begitu selesai diperiksa (yang tidak jadi diperiksa paling lambat 15 menit) dan tidak dicatat di log." />

    <form wire:submit="verify" class="space-y-4 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <x-nawasara-ui::form.label value="Berkas PDF" />
                {{-- Native: nawasara-ui has no file input component. --}}
                <input type="file" wire:model="document" accept="application/pdf,.pdf"
                    class="mt-1 block w-full text-xs text-neutral-600 file:mr-3 file:rounded-lg file:border-0 file:bg-emerald-50 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-emerald-700 hover:file:bg-emerald-100 dark:text-neutral-400 dark:file:bg-emerald-900/30 dark:file:text-emerald-400" />
                <div wire:loading wire:target="document" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Mengunggah...</div>
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">PDF, maks {{ intdiv(\Nawasara\AsnPortal\Http\Api\KisaraApp\TteController::maxBytes(), 1024 * 1024) }} MB.</p>
                @error('document') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <x-nawasara-ui::form.input type="password" label="Sandi Dokumen" wire:model="password" autocomplete="off" />
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Hanya untuk PDF bersandi. Tidak disimpan.</p>
                @error('password') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        <div class="flex items-center justify-end gap-3">
            <span wire:loading wire:target="verify" class="text-xs text-neutral-500 dark:text-neutral-400">Memeriksa ke BSrE, bisa sampai 1 menit...</span>
            <x-nawasara-ui::button type="submit" color="primary" wire:loading.attr="disabled" wire:target="verify,document">Periksa</x-nawasara-ui::button>
        </div>
    </form>

    @if ($failure)
        <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-700/50 dark:bg-amber-900/30 dark:text-amber-200">{{ $failure }}</div>
    @endif

    @if ($result)
        <div class="mt-4 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
            <div class="flex flex-wrap items-center gap-2">
                <x-nawasara-ui::badge :color="\Nawasara\AsnPortal\Support\Tte\TteLabels::color($result['conclusion'])">{{ \Nawasara\AsnPortal\Support\Tte\TteLabels::conclusion($result['conclusion']) }}</x-nawasara-ui::badge>
                <span class="text-sm text-neutral-700 dark:text-neutral-200">{{ $result['signature_count'] }} tanda tangan</span>
            </div>
            @if ($result['description'])
                <p class="mt-2 text-sm text-neutral-600 dark:text-neutral-300">{{ $result['description'] }}</p>
            @endif
        </div>

        @if (count($result['signatures']) > 0)
            <div class="mt-4">
                <x-nawasara-ui::table :headers="['Penanda tangan', 'Waktu', 'Keutuhan', 'Sertifikat', 'Stempel waktu', 'Berlaku sampai']">
                    <x-slot:table>
                        @foreach ($result['signatures'] as $i => $sig)
                            <tr wire:key="tte-signature-{{ $i }}">
                                <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">
                                    {{ $sig['signer_name'] ?? '-' }}
                                    @if ($sig['reason'])
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">Alasan: {{ $sig['reason'] }}</span>
                                    @endif
                                    @if ($sig['location'])
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">Lokasi: {{ $sig['location'] }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">{{ $fmt($sig['signed_at']) }}</td>
                                <td class="px-4 py-2.5 text-sm">
                                    @if ($sig['integrity_valid'] && ! $sig['modified'])
                                        <x-nawasara-ui::badge color="success">Utuh</x-nawasara-ui::badge>
                                    @else
                                        <x-nawasara-ui::badge color="danger">Berubah</x-nawasara-ui::badge>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-sm">
                                    @if ($sig['certificate_trusted'])
                                        <x-nawasara-ui::badge color="success">Tepercaya</x-nawasara-ui::badge>
                                    @else
                                        <x-nawasara-ui::badge color="danger">Tidak tepercaya</x-nawasara-ui::badge>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">
                                    {{ $sig['timestamp_by'] ?? '-' }}
                                    @if ($sig['timestamped_at'])
                                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $fmt($sig['timestamped_at']) }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">
                                    {{ $fmt($sig['cert_not_after']) }}
                                    @if ($sig['cert_expired_after_signing'])
                                        <span class="block text-xs text-amber-700 dark:text-amber-300">Sudah berakhir, tetapi tanda tangan dibuat saat masih berlaku.</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-slot:table>
                </x-nawasara-ui::table>
            </div>
        @endif
    @endif
</div>
