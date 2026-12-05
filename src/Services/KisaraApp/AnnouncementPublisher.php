<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Nawasara\AsnPortal\Jobs\SendAnnouncementJob;
use Nawasara\AsnPortal\Jobs\WithdrawAnnouncementJob;
use Nawasara\AsnPortal\Models\KisaraApp\Announcement;
use Nawasara\AsnPortal\Models\KisaraApp\Notification;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;

/**
 * Send and withdraw admin announcements (FR-19).
 *
 *   queue()     the admin's request: one row + audit, then the send job
 *   send()      the job: batches of 1000 inbox rows, push per batch
 *   withdraw()  the admin's request: status + audit, then the withdraw job
 *   removeFromInboxes()  the job: delete the rows in batches of 1000
 *
 * Push is at most once per batch: a batch's rows and cursor commit before
 * its push, so a worker killed between the two leaves that batch in the
 * inbox without a push, and the retry moves on. The inbox is the record;
 * the push is a nudge.
 *
 * Nothing heavier than one insert runs inside the admin's request. Audit
 * rows go to the activity log `kisara-app-announcements` with the admin as
 * causer: queued (who, target), completed / failed (count), withdrawn (who,
 * target, count, reason). The text of an announcement is not in the audit;
 * it stays on the announcement row.
 */
class AnnouncementPublisher
{
    public const LOG_NAME = 'kisara-app-announcements';

    public function __construct(
        private readonly AnnouncementAudience $audience,
        private readonly KisaraAppNotifier $notifier,
    ) {}

    /**
     * @param  array{title: string, body: string, target: string, opd_id: ?int}  $input  from Rules::normalize, already validated
     */
    public function queue(array $input, ?int $userId): Announcement
    {
        $announcement = DB::transaction(function () use ($input, $userId) {
            $row = Announcement::create([
                'title' => $input['title'],
                'body' => $input['body'],
                'target' => $input['target'],
                'target_opd_id' => $input['opd_id'],
                'status' => Rules::STATUS_QUEUED,
                'sent_by' => $userId,
            ]);

            // Not swallowed: no audit row, no announcement.
            $this->audit($row, 'queued', 'Pengumuman Kisara dikirim', $userId);

            return $row;
        });

        SendAnnouncementJob::dispatch($announcement->id);

        Log::info('kisara_app.announcement.queued', [
            'announcement_id' => $announcement->id,
            'target' => $announcement->target,
            'user_id' => $userId,
        ]);

        return $announcement;
    }

    /** The send job body. Resumes after the stored cursor; a withdrawn or finished announcement is left alone. */
    public function send(int $id): void
    {
        // Conditional update, so a withdrawal that landed first is never overwritten.
        Announcement::query()->whereKey($id)
            ->whereIn('status', [Rules::STATUS_QUEUED, Rules::STATUS_SENDING, Rules::STATUS_FAILED])
            ->update(['status' => Rules::STATUS_SENDING, 'updated_at' => now()]);
        $announcement = Announcement::find($id);

        if ($announcement === null || $announcement->status !== Rules::STATUS_SENDING) {
            Log::info('kisara_app.announcement.send.skipped', ['announcement_id' => $id, 'reason' => 'not_sendable']);

            return;
        }

        $result = AnnouncementFanOut::run(
            Log::channel(),
            $id,
            (int) $announcement->cursor,
            fn (int $after) => $this->audience->chunk($announcement->target, $announcement->target_opd_id, $after),
            fn (array $subs, int $cursor) => $this->storeBatch($id, $subs, $cursor),
            fn (array $subs) => $this->notifier->broadcast($subs, Rules::TOPIC, $announcement->title, Rules::PUSH_BODY, (string) $id),
            ['target' => $announcement->target],
            (int) $announcement->recipient_count,
        );

        if ($result['withdrawn']) {
            return;
        }

        $done = DB::transaction(function () use ($id) {
            $row = Announcement::lockForUpdate()->find($id);
            if ($row === null || $row->status !== Rules::STATUS_SENDING) {
                return null;
            }
            $row->update(['status' => Rules::STATUS_SENT, 'completed_at' => now()]);
            $this->audit($row, 'completed', 'Pengumuman Kisara terkirim', $row->sent_by);

            return $row;
        });

        if ($done === null) {
            Log::info('kisara_app.announcement.send.skipped', ['announcement_id' => $id, 'reason' => 'status_changed']);
        }
    }

    /** Called by the send job once its retries are spent. */
    public function markFailed(int $id, \Throwable $e): void
    {
        try {
            DB::transaction(function () use ($id) {
                $row = Announcement::lockForUpdate()->find($id);
                if ($row === null || in_array($row->status, [Rules::STATUS_WITHDRAWN, Rules::STATUS_SENT], true)) {
                    return;
                }
                $row->update(['status' => Rules::STATUS_FAILED]);
                $this->audit($row, 'failed', 'Pengumuman Kisara gagal terkirim sebagian', $row->sent_by);
            });
        } catch (\Throwable $inner) {
            Log::error('kisara_app.announcement.mark_failed.failed', ['announcement_id' => $id, 'error' => $inner::class]);
        }

        Log::error('kisara_app.announcement.send.given_up', ['announcement_id' => $id, 'error' => $e::class]);
    }

    /**
     * @throws \DomainException when it was already withdrawn
     */
    public function withdraw(Announcement $announcement, string $reason, ?int $userId): void
    {
        DB::transaction(function () use ($announcement, $reason, $userId) {
            // Locked so a send batch that is about to insert sees the status first.
            $row = Announcement::lockForUpdate()->findOrFail($announcement->id);
            if (! Rules::canWithdraw($row->status)) {
                throw new \DomainException('Announcement already withdrawn.');
            }

            $row->update([
                'status' => Rules::STATUS_WITHDRAWN,
                'withdrawn_by' => $userId,
                'withdrawn_at' => now(),
                'withdraw_reason' => trim($reason),
            ]);

            $this->audit($row, 'withdrawn', 'Pengumuman Kisara ditarik', $userId, ['reason' => trim($reason)]);
        });

        WithdrawAnnouncementJob::dispatch($announcement->id);

        Log::info('kisara_app.announcement.withdrawn', ['announcement_id' => $announcement->id, 'user_id' => $userId]);
    }

    /** Called by the withdraw job once its retries are spent: rows may remain in inboxes. */
    public function withdrawGivenUp(int $id, \Throwable $e): void
    {
        $left = 0;
        try {
            $left = Notification::query()->where('announcement_id', $id)->count();
        } catch (\Throwable) {
            // The count is only context for the log line.
        }

        Log::error('kisara_app.announcement.withdraw.given_up', ['announcement_id' => $id, 'rows_left' => $left, 'error' => $e::class]);
    }

    /** The withdraw job body: delete the inbox rows in batches. @return int rows deleted */
    public function removeFromInboxes(int $id): int
    {
        $started = hrtime(true);
        Log::info('kisara_app.announcement.withdraw.started', ['announcement_id' => $id]);

        try {
            $removed = 0;
            do {
                $ids = Notification::query()->where('announcement_id', $id)->limit(Rules::BATCH)->pluck('id');
                if ($ids->isEmpty()) {
                    break;
                }
                $removed += Notification::query()->whereIn('id', $ids)->delete();
            } while ($ids->count() === Rules::BATCH);
        } catch (\Throwable $e) {
            Log::error('kisara_app.announcement.withdraw.failed', [
                'announcement_id' => $id,
                'error' => $e::class,
                'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            ]);

            throw $e;
        }

        Log::info('kisara_app.announcement.withdraw.completed', [
            'announcement_id' => $id,
            'removed' => $removed,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
        ]);

        return $removed;
    }

    /**
     * Write one batch: the inbox rows not stored yet, the cursor and the
     * running count, in one transaction under the announcement row lock.
     *
     * @param  list<string>  $subs
     * @return list<string>|null  subs newly stored; null when withdrawn meanwhile
     */
    private function storeBatch(int $id, array $subs, int $cursor): ?array
    {
        return DB::transaction(function () use ($id, $subs, $cursor) {
            $row = Announcement::lockForUpdate()->find($id);
            if ($row === null || $row->status === Rules::STATUS_WITHDRAWN) {
                return null;
            }

            $subs = array_values(array_unique($subs));
            $existing = Notification::query()->where('announcement_id', $id)->whereIn('sub', $subs)->pluck('sub')->all();
            $new = array_values(array_diff($subs, $existing));

            if ($new !== []) {
                Notification::query()->insert(Rules::inboxRows(
                    $new, $id, $row->title, $row->body, now()->toDateTimeString(), fn () => (string) Str::uuid(),
                ));
            }

            $row->update(['cursor' => $cursor, 'recipient_count' => $row->recipient_count + count($new)]);

            return $new;
        });
    }

    /** @param array<string, mixed> $extra */
    private function audit(Announcement $row, string $event, string $description, ?int $userId, array $extra = []): void
    {
        activity(self::LOG_NAME)
            ->performedOn($row)
            ->causedBy($this->causer($userId))
            ->event($event)
            ->withProperties([
                'announcement_id' => $row->id,
                'user_id' => $userId,
                'target' => $row->target,
                'opd_id' => $row->target_opd_id,
                'recipient_count' => $row->recipient_count,
                'status' => $row->status,
            ] + $extra)
            ->log($description);
    }

    /**
     * The admin as a model, or null when that account is gone. Spatie's
     * resolver throws on an unknown id, and an audit written by the job
     * (completed, failed) must not fail because the sender was removed;
     * `user_id` in the properties still says who it was.
     */
    private function causer(?int $userId): ?Model
    {
        $model = config('auth.providers.users.model');

        return $userId !== null && is_string($model) && class_exists($model) ? $model::find($userId) : null;
    }
}
