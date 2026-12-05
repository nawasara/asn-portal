<?php

namespace Nawasara\AsnPortal\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementPublisher;

/**
 * Fans one announcement out to its inboxes and pushes (FR-19). Safe to
 * retry: each batch stores its rows and the resume cursor together, and
 * the inbox has unique(announcement_id, sub). Unique per announcement so
 * two workers never walk the same list at once.
 */
class SendAnnouncementJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** Seconds. ~12k inboxes plus one FCM call per device; the queue's retry_after must be above this. */
    public int $timeout = 1800;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $announcementId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'kisara-app-announcement-send:'.$this->announcementId;
    }

    public function handle(AnnouncementPublisher $publisher): void
    {
        $publisher->send($this->announcementId);
    }

    public function failed(\Throwable $e): void
    {
        app(AnnouncementPublisher::class)->markFailed($this->announcementId, $e);
    }
}
