<div class="mb-8">
    <x-nawasara-ui::page-header title="Aplikasi Kisara"
        description="Versi minimum dan yang disarankan untuk aplikasi Android Kisara, serta tautan bantuan. Aplikasi membaca nilai ini saat dibuka." />

    <div class="mb-4 grid grid-cols-1 gap-3 md:grid-cols-3">
        @foreach ([
            'min_version_code' => 'Versi minimum',
            'recommended_version_code' => 'Versi disarankan',
            'support_url' => 'Tautan bantuan',
        ] as $key => $label)
            <div wire:key="app-setting-{{ $key }}" class="rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
                <div class="flex items-start justify-between gap-2">
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $label }}</p>
                    @if ($this->current[$key]['source'] === 'database')
                        <x-nawasara-ui::badge color="info">Database</x-nawasara-ui::badge>
                    @else
                        <x-nawasara-ui::badge color="neutral">Env (bawaan)</x-nawasara-ui::badge>
                    @endif
                </div>
                <p class="mt-1 break-all text-sm font-semibold tabular-nums text-neutral-800 dark:text-neutral-100">
                    {{ $key === 'support_url' ? $this->current[$key]['value'] : ($this->current[$key]['value'] ?: '0 (tanpa batas)') }}
                </p>
            </div>
        @endforeach
    </div>

    <form wire:submit="save" class="space-y-4 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <x-nawasara-ui::form.input type="number" min="0" label="Versi Minimum" wire:model.live.debounce.300ms="minVersionCode" />
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Version code Android. 0 berarti tanpa batas.</p>
                @error('minVersionCode') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
            <div>
                <x-nawasara-ui::form.input type="number" min="0" label="Versi Disarankan" wire:model="recommendedVersionCode" />
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Tidak boleh lebih rendah dari versi minimum. 0 berarti tanpa kartu pembaruan.</p>
                @error('recommendedVersionCode') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        @if ($this->raisingMinimum)
            <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-700/50 dark:bg-amber-900/30 dark:text-amber-200">
                ASN dengan versi di bawah ini tidak bisa memakai aplikasi sampai memperbarui.
            </div>
        @endif

        <div>
            <x-nawasara-ui::form.input type="url" label="Tautan Bantuan" wire:model="supportUrl" placeholder="https://" />
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Harus diawali https.</p>
            @error('supportUrl') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div>
            <x-nawasara-ui::form.textarea label="Alasan Perubahan" wire:model="reason" :rows="2" maxlength="200"
                hint="Wajib, paling banyak 200 karakter. Tercatat di audit bersama nilai lama dan baru." />
            @error('reason') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex justify-end">
            <x-nawasara-ui::button type="submit" color="primary" wire:loading.attr="disabled" wire:target="save">Simpan</x-nawasara-ui::button>
        </div>
    </form>

    <form wire:submit="saveAttendanceTeaser" class="mt-4 space-y-4 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
        <div class="flex items-start justify-between gap-2">
            <div>
                <p class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Ubin Presensi segera hadir</p>
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
                    Menampilkan ubin "Presensi" berlabel "Segera hadir" dan tombol "Kabari saya saat siap" bagi ASN yang modul presensinya belum dibuka.
                    Mematikan sakelar menyembunyikan ubin; data minat tetap tersimpan.
                </p>
            </div>
            @if ($this->current['attendance_teaser']['value'])
                <x-nawasara-ui::badge color="success">Menyala</x-nawasara-ui::badge>
            @else
                <x-nawasara-ui::badge color="neutral">Mati</x-nawasara-ui::badge>
            @endif
        </div>

        <x-nawasara-ui::form.checkbox wire:model="attendanceTeaser" label="Tampilkan ubin Presensi segera hadir" />

        <div>
            <x-nawasara-ui::form.textarea label="Alasan Perubahan" wire:model="teaserReason" :rows="2" maxlength="200"
                hint="Wajib, paling banyak 200 karakter. Tercatat di audit bersama nilai lama dan baru." />
            @error('teaserReason') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex justify-end">
            <x-nawasara-ui::button type="submit" color="primary" wire:loading.attr="disabled" wire:target="saveAttendanceTeaser">Simpan Sakelar</x-nawasara-ui::button>
        </div>
    </form>

    <form wire:submit="saveLoginApproval" class="mt-4 space-y-4 rounded-lg border border-gray-200 bg-white p-4 dark:border-neutral-700 dark:bg-neutral-800">
        <div class="flex items-start justify-between gap-2">
            <div>
                <p class="text-sm font-semibold text-neutral-800 dark:text-neutral-100">Persetujuan masuk lewat aplikasi</p>
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
                    Setelah sandi SIMAS Hebat benar, ASN menyetujui masuk dari HP dengan mencocokkan angka dan sidik jari, menggantikan kode OTP.
                    Hanya untuk HP dengan aplikasi versi pendukung dan kunci layar aktif; selain itu tetap kode OTP. Uji coba = grup Akses Layanan "Kisara Mobile: Persetujuan masuk".
                </p>
            </div>
            @if ($this->current['login_approval']['value'] === 'all')
                <x-nawasara-ui::badge color="success">Semua ASN</x-nawasara-ui::badge>
            @elseif ($this->current['login_approval']['value'] === 'pilot')
                <x-nawasara-ui::badge color="info">Uji coba</x-nawasara-ui::badge>
            @else
                <x-nawasara-ui::badge color="neutral">Mati</x-nawasara-ui::badge>
            @endif
        </div>

        <div>
            <x-nawasara-ui::form.select label="Berlaku untuk" wire:model="loginApproval" placeholder=""
                :options="['off' => 'Mati', 'pilot' => 'Grup uji coba', 'all' => 'Semua ASN']" />
            @error('loginApproval') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div>
            <x-nawasara-ui::form.textarea label="Alasan Perubahan" wire:model="loginApprovalReason" :rows="2" maxlength="200"
                hint="Wajib, paling banyak 200 karakter. Tercatat di audit bersama nilai lama dan baru." />
            @error('loginApprovalReason') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>

        <div class="flex justify-end">
            <x-nawasara-ui::button type="submit" color="primary" wire:loading.attr="disabled" wire:target="saveLoginApproval">Simpan Sakelar</x-nawasara-ui::button>
        </div>
    </form>
</div>
