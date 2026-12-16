@php
    $s = $this->summary;
    $c = $this->connectivity;
    $totalVerify = array_sum(array_column($s['days'], 'verify'));
    $totalStatus = array_sum(array_column($s['days'], 'status'));
@endphp
<div wire:init="loadConnectivity">
    <x-nawasara-ui::page-header title="Pemakaian dari Aplikasi"
        description="Jumlah cek dari aplikasi Kisara 14 hari terakhir, tanpa data per ASN. Diperbarui tiap 5 menit.">
        <x-nawasara-ui::icon-button icon="refresh-cw" tooltip="Muat ulang" wire:click="refreshData" placement="left" />
    </x-nawasara-ui::page-header>

    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3">
        @if ($c === null)
            <x-nawasara-ui::stat-card compact label="Esign Client" value="Memeriksa..." color="neutral" icon="lucide-plug" />
        @else
            <x-nawasara-ui::stat-card compact label="Esign Client" :value="$c['success'] ? 'Terhubung' : 'Tidak terhubung'" :color="$c['success'] ? 'success' : 'danger'" icon="lucide-plug" />
        @endif
        <x-nawasara-ui::stat-card compact label="Cek dokumen (14 hari)" :value="$totalVerify" color="primary" icon="lucide-file-check" />
        <x-nawasara-ui::stat-card compact label="Cek status (14 hari)" :value="$totalStatus" color="info" icon="lucide-user-check" />
    </div>
    @if ($c !== null && ! $c['success'])
        <p class="mb-4 text-xs text-red-600 dark:text-red-400">{{ $c['message'] }}. Periksa kredensial Vault grup "esign" dan jaringan ke Esign Client.</p>
    @endif

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="lg:col-span-1">
            <x-nawasara-ui::table :headers="['Tanggal', 'Dokumen', 'Status']">
                <x-slot:table>
                    @foreach ($s['days'] as $day)
                        <tr wire:key="tte-day-{{ $day['date'] }}">
                            <td class="px-4 py-2 text-sm text-neutral-700 dark:text-neutral-200">{{ \Carbon\Carbon::parse($day['date'])->locale('id')->translatedFormat('j M') }}</td>
                            <td class="px-4 py-2 text-sm tabular-nums text-neutral-700 dark:text-neutral-200">{{ $day['verify'] }}</td>
                            <td class="px-4 py-2 text-sm tabular-nums text-neutral-700 dark:text-neutral-200">{{ $day['status'] }}</td>
                        </tr>
                    @endforeach
                </x-slot:table>
            </x-nawasara-ui::table>
        </div>

        @foreach (['verify_outcomes' => ['Hasil cek dokumen', 'conclusion'], 'status_outcomes' => ['Hasil cek status', 'status']] as $key => [$title, $kind])
            <div wire:key="tte-dist-{{ $key }}">
                <h3 class="mb-2 text-sm font-semibold text-neutral-800 dark:text-neutral-100">{{ $title }}</h3>
                @if (count($s[$key]) === 0)
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Belum ada cek dalam 14 hari terakhir.</p>
                @else
                    <x-nawasara-ui::table :headers="['Hasil', 'Jumlah']">
                        <x-slot:table>
                            @foreach ($s[$key] as $outcome => $count)
                                <tr wire:key="tte-{{ $key }}-{{ $outcome }}">
                                    <td class="px-4 py-2 text-sm text-neutral-700 dark:text-neutral-200">{{ $kind === 'conclusion' ? \Nawasara\AsnPortal\Support\Tte\TteLabels::conclusion((string) $outcome) : \Nawasara\AsnPortal\Support\Tte\TteLabels::status((string) $outcome) }}</td>
                                    <td class="px-4 py-2 text-sm tabular-nums text-neutral-700 dark:text-neutral-200">{{ number_format($count, 0, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        </x-slot:table>
                    </x-nawasara-ui::table>
                @endif
            </div>
        @endforeach
    </div>
    <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">
        @if ($c !== null)
            Koneksi diperiksa {{ \Carbon\Carbon::createFromTimestamp($c['checked_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y H:i') }} WIB,
        @endif
        statistik {{ \Carbon\Carbon::createFromTimestamp($s['generated_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y H:i') }} WIB.
    </p>
</div>
