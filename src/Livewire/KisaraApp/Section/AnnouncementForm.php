<?php

namespace Nawasara\AsnPortal\Livewire\KisaraApp\Section;

use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementAudience;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;

/**
 * Compose modal for an announcement (FR-19). Shows how many accounts the
 * target reaches and asks the admin to confirm that a push already shown
 * cannot be withdrawn. Sending only queues: the fan-out runs in a job.
 */
class AnnouncementForm extends Component
{
    public const MODAL = 'kisara-announcement-form';

    public string $title = '';

    public string $body = '';

    public string $target = Rules::TARGET_ALL;

    public string $opdId = '';

    public bool $understood = false;

    public function mount(): void
    {
        $this->authorize('kisara-app.manage');
    }

    #[Computed]
    public function targetOptions(): array
    {
        return app(AnnouncementAudience::class)->targetOptions();
    }

    #[Computed]
    public function opdOptions(): array
    {
        return app(AnnouncementAudience::class)->opdOptions();
    }

    /** Accounts the chosen target reaches now; null until the target is complete. */
    #[Computed]
    public function recipientEstimate(): ?int
    {
        $opd = $this->target === Rules::TARGET_OPD && ctype_digit($this->opdId) ? (int) $this->opdId : null;

        if (! isset($this->targetOptions[$this->target]) || ($this->target === Rules::TARGET_OPD && $opd === null)) {
            return null;
        }

        return app(AnnouncementAudience::class)->count($this->target, $opd);
    }

    #[On('kisara-announcement-compose')]
    public function open(): void
    {
        $this->authorize('kisara-app.manage');

        $this->reset(['title', 'body', 'target', 'opdId', 'understood']);
        $this->resetErrorBag();
        $this->dispatch('modal-open:'.self::MODAL);
    }

    public function send(): void
    {
        $this->authorize('kisara-app.manage');

        $input = ['title' => $this->title, 'body' => $this->body, 'target' => $this->target, 'opd_id' => $this->opdId];
        $errors = Rules::validate($input, $this->opdOptions);
        if (! isset($errors['target']) && ! isset($this->targetOptions[$this->target])) {
            $errors['target'] = 'Sasaran ini tidak tersedia di instalasi ini.';
        }
        if (! $this->understood) {
            $errors['understood'] = 'Centang dulu bahwa push yang sudah tampil tidak dapat ditarik.';
        }

        $this->resetErrorBag();
        if ($errors !== []) {
            foreach ($errors as $field => $message) {
                $this->addError($field === 'opd_id' ? 'opdId' : $field, $message);
            }

            return;
        }

        app(AnnouncementPublisher::class)->queue(Rules::normalize($input), auth()->id());

        $this->dispatch('modal-close:'.self::MODAL);
        $this->dispatch('kisara-announcement-saved');
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Pengumuman masuk antrean kirim. Status dan jumlah penerima muncul di daftar.']);
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.kisara-app.section.announcement-form');
    }
}
