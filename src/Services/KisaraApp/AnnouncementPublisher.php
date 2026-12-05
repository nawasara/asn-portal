<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Nawasara\AsnPortal\Jobs\PushAnnouncementJob;
use Nawasara\AsnPortal\Jobs\SendAnnouncementJob;
use Nawasara\AsnPortal\Jobs\WithdrawAnnouncementJob;
use Nawasara\AsnPortal\Models\KisaraApp\Announcement;
use Nawasara\AsnPortal\Models\KisaraApp\Notification;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;

/**
 * Send and withdraw admin announcements (FR-19).
 *
 *   queue()        the admin's request: one row + audit, then step 0
 *   sendStep()     one job execution: one batch of up to 1000 inbox rows,
 *                  its push jobs, then the next step
 *   pushBatch()    one push job: up to PUSH_CHUNK accounts
 *   withdraw()     the admin's request: status + audit, then withdraw step 0
 *   withdrawStep() one job execution: delete up to 1000 inbox rows, then
 *                  the next step
 *
 * Why one batch per execution: the production queue re-picks a job after
 * 90 s (retry_after) while it may still be running. Each step is short and
 * claims its batch atomically: under the announcement row lock it checks
 * that the stored cursor is still the one it was dispatched for, writes the
 * rows and advances the cursor in the same transaction. A duplicate or
 * re-picked execution of the same cursor finds the cursor moved and writes
 * nothing (it only re-dispatches the step for the current cursor, which the
 * job's unique lock drops when that step is already pending or running;
 * this also restarts a chain whose worker died between commit and dispatch).
 *
 * Push is at most once per batch: push jobs are dispatched after the batch
 * commits and are never retried. The inbox is the record; the push a nudge.
 *
 * Audit rows go to the activity log `kisara-app-announcements` with the
 * admin as causer: queued (who, target), completed / failed (count),
 * withdrawn (who, target, count, reason). The text stays on the row.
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

        SendAnnouncementJob::dispatch($announcement->id, 0);

        Log::info('kisara_app.announcement.queued', [
            'announcement_id' => $announcement->id,
            'target' => $announcement->target,
            'user_id' => $userId,
        ]);

        return $announcement;
    }

    /** One send step: the batch after `$cursor`. Safe to run twice for the same cursor. */
    public function sendStep(int $id, int $cursor): void
    {
        $row = Announcement::find($id);
        $gate = Rules::gate($row?->status, (int) $row?->cursor, $cursor);

        if ($gate === Rules::STEP_STOP) {
            return;
        }
        if ($gate === Rules::STEP_STALE) {
            // Either a duplicate, or the step after a crash between commit
            // and dispatch: make sure the current cursor has a step.
            SendAnnouncementJob::dispatch($id, (int) $row->cursor);
            Log::info('kisara_app.announcement.send.step_skipped', ['announcement_id' => $id, 'cursor' => $cursor, 'reason' => 'stale']);

            return;
        }

        try {
            if ($row->status === Rules::STATUS_QUEUED) {
                $this->start($row);
            }

            $chunk = $this->audience->chunk($row->target, $row->target_opd_id, $cursor);

            if (Rules::nextAction($chunk) === Rules::NEXT_FINISH) {
                $this->finish($id, $cursor);

                return;
            }

            $stored = $this->claimBatch($id, $cursor, $chunk);
            if ($stored === null) {
                Log::info('kisara_app.announcement.send.step_skipped', ['announcement_id' => $id, 'cursor' => $cursor, 'reason' => 'not_claimed']);

                return;
            }

            foreach (Rules::pushChunks($stored) as $subs) {
                PushAnnouncementJob::dispatch($id, $subs);
            }
            SendAnnouncementJob::dispatch($id, $chunk['cursor']);
        } catch (\Throwable $e) {
            Log::error('kisara_app.announcement.send.failed', [
                'announcement_id' => $id,
                'target' => $row->target,
                'cursor' => $cursor,
                'count' => (int) $row->recipient_count,
                'error' => $e::class,
            ]);

            throw $e;
        }
    }

    /** One push job: accounts whose inbox rows were just written. Nothing after a withdrawal. */
    public function pushBatch(int $id, array $subs): void
    {
        $row = Announcement::find($id);
        if ($row === null || $row->status === Rules::STATUS_WITHDRAWN) {
            return;
        }

        $this->notifier->broadcast(array_values($subs), Rules::TOPIC, $row->title, Rules::PUSH_BODY, (string) $id);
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
            // Locked so a send step that is about to claim a batch sees the status first.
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

        WithdrawAnnouncementJob::dispatch($announcement->id, 0, 0, self::nowMs());

        Log::info('kisara_app.announcement.withdrawn', ['announcement_id' => $announcement->id, 'user_id' => $userId]);
        Log::info('kisara_app.announcement.withdraw.started', ['announcement_id' => $announcement->id]);
    }

    /**
     * One withdraw step: delete up to 1000 inbox rows, then the next step
     * while full batches come back. `started` is logged by withdraw(), once.
     */
    public function withdrawStep(int $id, int $step, int $removedSoFar, int $startedMs): void
    {
        try {
            $ids = Notification::query()->where('announcement_id', $id)->limit(Rules::BATCH)->pluck('id');
            $deleted = $ids->isEmpty() ? 0 : Notification::query()->whereIn('id', $ids)->delete();
        } catch (\Throwable $e) {
            Log::error('kisara_app.announcement.withdraw.failed', [
                'announcement_id' => $id,
                'removed' => $removedSoFar,
                'error' => $e::class,
                'duration_ms' => Rules::elapsedMs($startedMs, self::nowMs()),
            ]);

            throw $e;
        }

        $removed = $removedSoFar + $deleted;

        if (Rules::continueWithdraw($ids->count())) {
            WithdrawAnnouncementJob::dispatch($id, $step + 1, $removed, $startedMs);

            return;
        }

        Log::info('kisara_app.announcement.withdraw.completed', [
            'announcement_id' => $id,
            'removed' => $removed,
            'duration_ms' => Rules::elapsedMs($startedMs, self::nowMs()),
        ]);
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

    /** queued -> sending, once; the execution that wins logs `started`. */
    private function start(Announcement $row): void
    {
        $won = Announcement::query()->whereKey($row->id)->where('status', Rules::STATUS_QUEUED)
            ->update(['status' => Rules::STATUS_SENDING, 'started_at' => now(), 'updated_at' => now()]);

        if ($won === 1) {
            Log::info('kisara_app.announcement.send.started', ['announcement_id' => $row->id, 'target' => $row->target]);
        }
    }

    /** sending -> sent, once, at the cursor this step was dispatched for; logs `completed`. */
    private function finish(int $id, int $cursor): void
    {
        $row = DB::transaction(function () use ($id, $cursor) {
            $row = Announcement::lockForUpdate()->find($id);
            if ($row === null || ! Rules::canClaim($row->status, (int) $row->cursor, $cursor)) {
                return null;
            }
            $row->update(['status' => Rules::STATUS_SENT, 'completed_at' => now()]);
            $this->audit($row, 'completed', 'Pengumuman Kisara terkirim', $row->sent_by);

            return $row;
        });

        if ($row === null) {
            return;
        }

        Log::info('kisara_app.announcement.send.completed', [
            'announcement_id' => $id,
            'target' => $row->target,
            'count' => (int) $row->recipient_count,
            'duration_ms' => Rules::elapsedMs($row->started_at === null ? null : (int) round($row->started_at->getPreciseTimestamp(3)), self::nowMs()),
        ]);
    }

    /**
     * Claim and write one batch: under the announcement row lock, only when
     * the stored cursor is still `$cursor` and it is still being sent. Rows,
     * the new cursor and the running count commit together.
     *
     * @param  array{cursor: int, subs: list<string>}  $chunk
     * @return list<string>|null  subs newly stored; null when not claimed (duplicate step, withdrawn)
     */
    private function claimBatch(int $id, int $cursor, array $chunk): ?array
    {
        return DB::transaction(function () use ($id, $cursor, $chunk) {
            $row = Announcement::lockForUpdate()->find($id);
            if ($row === null || ! Rules::canClaim($row->status, (int) $row->cursor, $cursor)) {
                return null;
            }

            $subs = array_values(array_unique($chunk['subs']));
            $existing = $subs === [] ? [] : Notification::query()->where('announcement_id', $id)->whereIn('sub', $subs)->pluck('sub')->all();
            $new = array_values(array_diff($subs, $existing));

            if ($new !== []) {
                Notification::query()->insert(Rules::inboxRows(
                    $new, $id, $row->title, $row->body, now()->toDateTimeString(), fn () => (string) Str::uuid(),
                ));
            }

            $row->update(['cursor' => $chunk['cursor'], 'recipient_count' => $row->recipient_count + count($new)]);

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
     * resolver throws on an unknown id, and an audit written by a job
     * (completed, failed) must not fail because the sender was removed;
     * `user_id` in the properties still says who it was.
     */
    private function causer(?int $userId): ?Model
    {
        $model = config('auth.providers.users.model');

        return $userId !== null && is_string($model) && class_exists($model) ? $model::find($userId) : null;
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
