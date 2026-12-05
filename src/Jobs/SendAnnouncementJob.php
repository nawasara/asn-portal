<?php

namespace Nawasara\AsnPortal\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;

/**
 * One step of an announcement send (FR-19): the batch of up to 1000 inbox
 * rows after `cursor`, its push jobs, then the step for the next cursor.
 *
 * Kept short on purpose: the production queue re-picks a job after 90 s
 * (retry_after) while it may still run. The batch is claimed under the
 * announcement row lock against the stored cursor, so a duplicate or
 * re-picked execution of the same cursor writes nothing; it only makes sure
 * the step for the current cursor exists. Unique per (announcement, cursor)
 * while queued or running, so that re-dispatch is dropped when the step is
 * already there (needs a shared cache lock store, as every ShouldBeUnique).
 */
class SendAnnouncementJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** Seconds. One page query, one transaction of 1000 rows, a few dispatches. */
    public int $timeout = 55;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public int $uniqueFor = 600;

    public function __construct(public readonly int $announcementId, public readonly int $cursor = 0)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'kisara-app-announcement-send:'.$this->announcementId.':'.$this->cursor;
    }

    public function handle(AnnouncementPublisher $publisher): void
    {
        $publisher->sendStep($this->announcementId, $this->cursor);
    }

    public function failed(\Throwable $e): void
    {
        app(AnnouncementPublisher::class)->markFailed($this->announcementId, $e);
    }
}
