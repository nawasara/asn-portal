<?php

namespace Nawasara\AsnPortal\Livewire\Tte\Section;

use Livewire\Component;
use Livewire\WithFileUploads;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Services\Tte\TteChecker;
use Nawasara\AsnPortal\Services\Tte\TteUsage;
use Nawasara\AsnPortal\Support\Tte\TtePdf;

/**
 * Verify a signed PDF for the help desk (FR-38). The Livewire temporary file
 * is deleted as soon as it is read; the document is never kept and never
 * logged, and the password is cleared after each attempt.
 */
class Verify extends Component
{
    use WithFileUploads;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $document = null;

    public string $password = '';

    /** @var array<string, mixed>|null TteVerifyPresenter::present() */
    public ?array $result = null;

    public ?string $failure = null;

    public function mount(): void
    {
        $this->authorize('asn-portal.tte.check');
    }

    public function verify(): void
    {
        $this->authorize('asn-portal.tte.check');
        $this->result = null;
        $this->failure = null;

        $maxKb = TtePdf::DEFAULT_MAX_BYTES / 1024;
        $this->validate([
            'document' => ['required', 'file', 'max:'.$maxKb],
            'password' => ['nullable', 'string', 'max:256'],
        ], [
            'document.required' => 'Pilih berkas PDF.',
            'document.max' => 'Berkas lebih dari 10 MB.',
        ]);

        $bytes = (string) $this->document->get();
        $this->document->delete();
        $this->document = null;
        $password = $this->password === '' ? null : $this->password;
        $this->password = '';

        $check = TtePdf::check($bytes, TtePdf::DEFAULT_MAX_BYTES);
        if ($check !== TtePdf::OK) {
            $this->addError('document', $check === TtePdf::TOO_LARGE ? 'Berkas lebih dari 10 MB.' : 'Berkas bukan PDF.');

            return;
        }

        @set_time_limit(EsignClient::VERIFY_TIMEOUT + 30);
        $outcome = app(TteChecker::class)->verify($bytes, $password, TteUsage::SOURCE_ADMIN);

        if ($outcome['outcome'] === 'ok') {
            $this->result = $outcome['result'];

            return;
        }

        $this->failure = match ($outcome['outcome']) {
            TteChecker::PASSWORD_REQUIRED => 'Dokumen bersandi. Isi sandinya lalu unggah ulang.',
            TteChecker::PASSWORD_INVALID => 'Sandi dokumen salah. Unggah ulang dengan sandi yang benar.',
            default => 'Layanan TTE BSrE sedang tidak dapat dihubungi. Coba lagi nanti.',
        };
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.tte.section.verify');
    }
}
