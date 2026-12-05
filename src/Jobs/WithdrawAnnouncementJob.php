<?php

namespace Nawasara\AsnPortal\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;

/**
 * Removes a withdrawn announcement from every inbox, 1000 rows at a time.
 * Idempotent: a retry deletes whatever is left.
 */
class WithdrawAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $announcementId)
    {
        $this->afterCommit();
    }

    public function handle(AnnouncementPublisher $publisher): void
    {
        $publisher->removeFromInboxes($this->announcementId);
    }

    public function failed(\Throwable $e): void
    {
        app(AnnouncementPublisher::class)->withdrawGivenUp($this->announcementId, $e);
    }
}
