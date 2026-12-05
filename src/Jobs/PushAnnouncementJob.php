<?php

namespace Nawasara\AsnPortal\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;

/**
 * The push for up to KisaraAppAnnouncement::PUSH_CHUNK accounts whose
 * inbox rows a send step just wrote. Separate from the step because each
 * FCM call may take seconds, so pushing 1000 accounts inline could outlast
 * the queue's retry_after.
 *
 * Never retried (tries 1): a second attempt would show the announcement
 * twice on a phone, and a re-picked execution is failed by the worker
 * instead of run. Push is at most once; the inbox is the record.
 */
class PushAnnouncementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    /** @param list<string> $subs */
    public function __construct(public readonly int $announcementId, public readonly array $subs)
    {
        $this->afterCommit();
    }

    public function handle(AnnouncementPublisher $publisher): void
    {
        $publisher->pushBatch($this->announcementId, $this->subs);
    }

    /** Timeout or error: the push for these accounts is dropped, never repeated. */
    public function failed(\Throwable $e): void
    {
        \Illuminate\Support\Facades\Log::warning('kisara_app.announcement.push.failed', [
            'announcement_id' => $this->announcementId,
            'accounts' => count($this->subs),
            'error' => $e::class,
        ]);
    }
}
