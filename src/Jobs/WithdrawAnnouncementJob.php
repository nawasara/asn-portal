<?php

namespace Nawasara\AsnPortal\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;

/**
 * One step of removing a withdrawn announcement from the inboxes: delete
 * up to 1000 rows, then dispatch the next step while full batches come
 * back. Short for the same reason as SendAnnouncementJob. Unique per
 * (announcement, step) while queued or running, so one step cannot fork
 * into two chains; deleting is idempotent either way. The running total
 * and start time ride along for the completed log line.
 */
class WithdrawAnnouncementJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 55;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public int $uniqueFor = 600;

    public function __construct(
        public readonly int $announcementId,
        public readonly int $step,
        public readonly int $removedSoFar,
        public readonly int $startedMs,
    ) {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'kisara-app-announcement-withdraw:'.$this->announcementId.':'.$this->step;
    }

    public function handle(AnnouncementPublisher $publisher): void
    {
        $publisher->withdrawStep($this->announcementId, $this->step, $this->removedSoFar, $this->startedMs);
    }

    public function failed(\Throwable $e): void
    {
        app(AnnouncementPublisher::class)->withdrawGivenUp($this->announcementId, $e);
    }
}
