<?php

namespace Nawasara\AsnPortal\Livewire\KisaraApp\Section;

use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;
use Nawasara\AsnPortal\Models\KisaraApp\Announcement;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementAudience;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;
use Nawasara\AuthPrimitives\Traits\WithSudo;

/**
 * Announcements sent to Kisara Mobile (FR-19): newest first, with target,
 * status and recipient count, and "Tarik" to remove one from every inbox.
 * Withdrawing needs a reason and sudo (AGENTS §6) and is audited; a push
 * already shown on a phone stays there, and the modal says so.
 */
class Announcements extends Component
{
    use WithPagination, WithSudo;

    public const WITHDRAW_MODAL = 'kisara-announcement-withdraw';

    public ?int $withdrawingId = null;

    public string $reason = '';

    public function mount(): void
    {
        $this->authorize('kisara-app.manage');
    }

    #[Computed]
    public function announcements()
    {
        return Announcement::query()->orderByDesc('id')->paginate(20);
    }

    /** @return array<int, string> users id => name for the "sent by" column of this page */
    #[Computed]
    public function senders(): array
    {
        $ids = collect($this->announcements->items())->pluck('sent_by')->filter()->unique()->values()->all();

        return $ids === [] ? [] : DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    #[Computed]
    public function opdNames(): array
    {
        return app(AnnouncementAudience::class)->opdOptions();
    }

    #[Computed]
    public function withdrawing(): ?Announcement
    {
        return $this->withdrawingId !== null ? Announcement::find($this->withdrawingId) : null;
    }

    public function openWithdraw(int $id): void
    {
        $this->authorize('kisara-app.manage');

        $this->withdrawingId = $id;
        $this->reason = '';
        $this->resetErrorBag();
        unset($this->withdrawing);
        $this->dispatch('modal-open:'.self::WITHDRAW_MODAL);
    }

    public function withdraw(): void
    {
        $this->authorize('kisara-app.manage');

        $announcement = $this->withdrawing;
        if ($announcement === null || ! Rules::canWithdraw($announcement->status)) {
            $this->dispatch('modal-close:'.self::WITHDRAW_MODAL);
            $this->dispatch('toast', ['type' => 'info', 'message' => 'Pengumuman ini sudah ditarik.']);

            return;
        }

        $error = Rules::validateReason($this->reason);
        if ($error !== null) {
            $this->addError('reason', $error);

            return;
        }

        if (! $this->requireSudo('menarik pengumuman dari kotak kabar aplikasi Kisara')) {
            return;
        }

        try {
            app(AnnouncementPublisher::class)->withdraw($announcement, $this->reason, auth()->id());
        } catch (\DomainException) {
            // Withdrawn by another admin in the meantime: same outcome.
        }

        $this->withdrawingId = null;
        $this->reason = '';
        $this->dispatch('modal-close:'.self::WITHDRAW_MODAL);
        $this->refreshRows();
        $this->dispatch('toast', ['type' => 'success', 'message' => 'Pengumuman ditarik dan sedang dihapus dari kotak kabar. Push yang sudah tampil di HP tidak ikut terhapus.']);
    }

    #[On('kisara-announcement-saved')]
    public function refreshRows(): void
    {
        unset($this->announcements, $this->senders, $this->withdrawing);
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.kisara-app.section.announcements');
    }
}
