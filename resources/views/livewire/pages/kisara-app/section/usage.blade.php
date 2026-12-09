@php($s = $this->summary)
<div>
    <x-nawasara-ui::page-header title="Pemakaian Aplikasi"
        description="Angka gabungan, tanpa daftar per ASN. Diperbarui tiap 10 menit.">
        <x-nawasara-ui::icon-button icon="refresh-cw" tooltip="Muat ulang" wire:click="refreshData" placement="left" />
    </x-nawasara-ui::page-header>

    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5">
        <x-nawasara-ui::stat-card compact label="HP aktif" :value="$s['devices']['active']" color="primary" icon="lucide-smartphone" />
        <x-nawasara-ui::stat-card compact label="HP dicabut" :value="$s['devices']['revoked']" color="neutral" icon="lucide-smartphone-nfc" />
        <x-nawasara-ui::stat-card compact label="ASN aktif 30 hari" :value="$s['active_asn']" color="success" icon="lucide-users" />
        <x-nawasara-ui::stat-card compact label="ASN berminat presensi" :value="$s['attendance_interest'] ?? 0" color="info" icon="lucide-calendar-check" />
        <x-nawasara-ui::stat-card compact label="Kabar belum dibuka" :value="$s['notifications']['unread_share'] === null ? '-' : $s['notifications']['unread_share'].' %'" color="warning" icon="lucide-bell" />
    </div>

    @if ($s['notifications']['total'] === 0)
        <x-nawasara-ui::empty-state icon="lucide-bell-off" title="Belum ada kabar terkirim"
            description="Angka muncul setelah ada kabar masuk ke kotak aplikasi dalam 7 hari terakhir." />
    @else
        <x-nawasara-ui::table :headers="['Jenis kabar (7 hari)', 'Terkirim', 'Belum dibuka']">
            <x-slot:table>
                @foreach ($s['notifications']['by_type'] as $row)
                    <tr wire:key="kisara-app-type-{{ $row['type'] }}">
                        <td class="px-4 py-2.5 text-sm text-neutral-700 dark:text-neutral-200">{{ $row['label'] }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-neutral-700 dark:text-neutral-200">{{ number_format($row['total'], 0, ',', '.') }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-neutral-500 dark:text-neutral-400">{{ number_format($row['unread'], 0, ',', '.') }}</td>
                    </tr>
                @endforeach
            </x-slot:table>
        </x-nawasara-ui::table>
        <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">
            Terkirim = kabar yang masuk ke kotak aplikasi (push dikirim terpisah, jumlah gagal dan dibuka belum dicatat per kabar).
            Diperbarui {{ \Carbon\Carbon::createFromTimestamp($s['generated_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y H:i') }} WIB.
        </p>
    @endif

    @php($la = $s['login_approvals'] ?? null)
    <h3 class="mb-2 mt-6 text-sm font-semibold text-neutral-800 dark:text-neutral-100">Persetujuan masuk lewat aplikasi (30 hari)</h3>
    @if ($la === null)
        <p class="text-sm text-neutral-500 dark:text-neutral-400">Jumlah persetujuan masuk sedang tidak tersedia. Coba muat ulang beberapa saat lagi.</p>
    @else
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
            <x-nawasara-ui::stat-card compact label="Disetujui" :value="$la['approved']" color="success" icon="lucide-shield-check" />
            <x-nawasara-ui::stat-card compact label="Ditolak: bukan saya" :value="$la['denied_not_me']" color="danger" icon="lucide-shield-x" />
            <x-nawasara-ui::stat-card compact label="Ditolak: angka salah" :value="$la['denied_wrong_number']" color="warning" icon="lucide-hash" />
            <x-nawasara-ui::stat-card compact label="Habis waktu" :value="$la['expired']" color="neutral" icon="lucide-timer-off" />
            <x-nawasara-ui::stat-card compact label="Akun dijeda" :value="$la['paused']" color="info" icon="lucide-pause-circle" />
        </div>
        <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">
            Dari {{ number_format($la['total'], 0, ',', '.') }} permintaan; {{ number_format($la['cancelled'], 0, ',', '.') }} dibatalkan di halaman masuk ("Coba cara lain").
        </p>
    @endif
</div>
