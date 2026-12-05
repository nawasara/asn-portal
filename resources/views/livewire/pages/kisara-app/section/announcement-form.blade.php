<div>
    <x-nawasara-ui::modal id="kisara-announcement-form" title="Tulis Pengumuman" maxWidth="lg">
        <div class="space-y-4">
            <div>
                <x-nawasara-ui::form.input label="Judul" wire:model="title" maxlength="60" />
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Paling banyak 60 karakter. Judul ikut tampil di push, jadi tanpa alamat email atau NIP.</p>
                @error('title') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            <div>
                <x-nawasara-ui::form.textarea label="Isi" wire:model="body" :rows="5" maxlength="500"
                    hint="Paling banyak 500 karakter. Isi hanya terbaca di kotak kabar aplikasi, tidak dikirim lewat push." />
                @error('body') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <x-nawasara-ui::form.select label="Sasaran" wire:model.live="target" :options="$this->targetOptions" placeholder="Pilih sasaran" />
                    @error('target') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                @if ($target === 'opd')
                    <div>
                        <x-nawasara-ui::form.select label="OPD" wire:model.live="opdId" :options="$this->opdOptions" placeholder="Pilih OPD" />
                        @error('opdId') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>
                @endif
            </div>

            @if ($this->recipientEstimate !== null)
                <p class="text-sm text-neutral-700 dark:text-neutral-200">
                    Perkiraan penerima: <span class="font-semibold tabular-nums">{{ number_format($this->recipientEstimate, 0, ',', '.') }}</span> akun ASN.
                    Push hanya sampai ke yang memasang aplikasi dan menyalakan sakelar Pengumuman.
                </p>
            @endif

            <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-700/50 dark:bg-amber-900/30 dark:text-amber-200">
                Pengumuman bisa ditarik dari kotak kabar nanti, tetapi push yang sudah tampil di HP tidak dapat ditarik.
            </div>

            <div>
                <x-nawasara-ui::form.checkbox wire:model="understood" label="Saya paham push yang sudah tampil tidak dapat ditarik" />
                @error('understood') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>
        </div>

        <x-slot:footer>
            <x-nawasara-ui::button color="neutral" x-on:click="$dispatch('close-modal', 'kisara-announcement-form')">Batal</x-nawasara-ui::button>
            <x-nawasara-ui::button color="primary" wire:click="send" wire:loading.attr="disabled" wire:target="send">Kirim</x-nawasara-ui::button>
        </x-slot:footer>
    </x-nawasara-ui::modal>
</div>
