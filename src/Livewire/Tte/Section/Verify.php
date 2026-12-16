<?php

namespace Nawasara\AsnPortal\Livewire\Tte\Section;

use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Nawasara\AsnPortal\Http\Api\KisaraApp\TteController;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Services\Tte\TteAdminUploads;
use Nawasara\AsnPortal\Services\Tte\TteChecker;
use Nawasara\AsnPortal\Services\Tte\TteUsage;
use Nawasara\AsnPortal\Services\Tte\TteVerifyGate;
use Nawasara\AsnPortal\Support\Tte\TtePdf;

/**
 * Verify a signed PDF for the help desk (FR-38).
 *
 * The upload sits in Livewire's temporary directory only until it is
 * checked: it is deleted when it fails the size or %PDF- check on upload,
 * and in `finally` once verify() has read it. Abandoned uploads are
 * registered and purged after 15 minutes (TteAdminUploads). The document is
 * never logged and the password is cleared after every attempt. Shares the
 * global verification slots with the app (TteVerifyGate).
 */
class Verify extends Component
{
    use WithFileUploads;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $document = null;

    public string $password = '';

    /** @var array<string, mixed>|null TteVerifyPresenter::present() */
    #[Locked]
    public ?array $result = null;

    #[Locked]
    public ?string $failure = null;

    public function boot(): void
    {
        $this->authorize('asn-portal.tte.check');
    }

    /** Runs right after the upload: refuse and delete a wrong file at once. */
    public function updatedDocument(): void
    {
        if (! is_object($this->document)) {
            return;
        }
        app(TteAdminUploads::class)->remember($this->document->getFilename());

        $max = TteController::maxBytes();
        $size = (int) $this->document->getSize();
        $head = $size > 0 ? (string) $this->readHead() : '';
        $check = $size > $max ? TtePdf::TOO_LARGE : TtePdf::check($head, $max);

        if ($check !== TtePdf::OK) {
            $this->discardDocument();
            $this->addError('document', $check === TtePdf::TOO_LARGE ? 'Berkas lebih dari '.intdiv($max, 1024 * 1024).' MB.' : 'Berkas bukan PDF.');
        }
    }

    public function verify(): void
    {
        $this->result = null;
        $this->failure = null;
        $max = TteController::maxBytes();

        $slot = null;
        try {
            $this->validate([
                'document' => ['required', 'file', 'max:'.intdiv($max, 1024)],
                'password' => ['nullable', 'string', 'max:'.TtePdf::MAX_PASSWORD],
            ], [
                'document.required' => 'Pilih berkas PDF.',
                'document.max' => 'Berkas lebih dari '.intdiv($max, 1024 * 1024).' MB.',
            ]);

            $slot = app(TteVerifyGate::class)->acquire();
            if ($slot === null) {
                $this->failure = 'Pemeriksaan sedang penuh, coba lagi sebentar lagi.';

                return;
            }

            $bytes = (string) $this->document->get();
            $this->discardDocument();
            $password = $this->password === '' ? null : $this->password;

            $check = TtePdf::check($bytes, $max);
            if ($check !== TtePdf::OK) {
                $this->addError('document', $check === TtePdf::TOO_LARGE ? 'Berkas lebih dari '.intdiv($max, 1024 * 1024).' MB.' : 'Berkas bukan PDF.');

                return;
            }

            @set_time_limit(EsignClient::VERIFY_TIMEOUT + 30);
            $outcome = app(TteChecker::class)->verify($bytes, $password, TteUsage::SOURCE_ADMIN);
            unset($bytes);

            if ($outcome['outcome'] === 'ok') {
                $this->result = $outcome['result'];

                return;
            }

            $this->failure = match ($outcome['outcome']) {
                TteChecker::PASSWORD_REQUIRED => 'Dokumen bersandi. Isi sandinya lalu unggah ulang.',
                TteChecker::PASSWORD_INVALID => 'Sandi dokumen salah. Unggah ulang dengan sandi yang benar.',
                default => 'Layanan TTE BSrE sedang tidak dapat dihubungi. Coba lagi nanti.',
            };
        } finally {
            $slot?->release();
            $this->password = '';
            // On a failed validation the upload is no longer useful either.
            $this->discardDocument();
        }
    }

    private function readHead(): string
    {
        $stream = $this->document->readStream();
        try {
            return is_resource($stream) ? (string) fread($stream, 1024) : '';
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function discardDocument(): void
    {
        if (is_object($this->document)) {
            try {
                $this->document->delete();
            } catch (\Throwable) {
                // Left for TteAdminUploads::purge().
            }
        }
        $this->document = null;
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.tte.section.verify');
    }
}
