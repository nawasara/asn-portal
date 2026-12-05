<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Rules of an admin announcement to Kisara Mobile (FR-19). Pure: no
 * framework, no database.
 *
 * The title goes out by push, so it must pass the push guard
 * (KisaraAppPushPayload: no `@`, no 18-digit run) at input time rather than
 * be silently replaced later. The body is never pushed: the push carries the
 * title and PUSH_BODY, and the app reads the full text from the inbox API.
 */
final class KisaraAppAnnouncement
{
    public const TOPIC = 'announcement';

    public const TITLE_MAX = 60;

    public const BODY_MAX = 500;

    public const REASON_MAX = 200;

    public const TARGET_ALL = 'all';

    public const TARGET_OPD = 'opd';

    public const TARGET_PIC = 'pic';

    public const TARGETS = [self::TARGET_ALL, self::TARGET_OPD, self::TARGET_PIC];

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_WITHDRAWN = 'withdrawn';

    /** Inbox rows written per insert, and recipients resolved per query. */
    public const BATCH = 1000;

    /** Fixed push text: an admin-typed body never reaches FCM. */
    public const PUSH_BODY = 'Pengumuman baru dari Diskominfo. Buka aplikasi Kisara untuk membacanya.';

    /**
     * @param  array{title?: mixed, body?: mixed, target?: mixed, opd_id?: mixed}  $input
     * @param  array<int, string>  $opds  known OPD id => name
     * @return array<string, string>  field => message (Indonesian, shown to the admin); empty when valid
     */
    public static function validate(array $input, array $opds): array
    {
        $errors = [];
        $title = trim((string) ($input['title'] ?? ''));
        $body = trim((string) ($input['body'] ?? ''));
        $target = (string) ($input['target'] ?? '');

        if ($title === '') {
            $errors['title'] = 'Judul wajib diisi.';
        } elseif (mb_strlen($title) > self::TITLE_MAX) {
            $errors['title'] = 'Judul paling banyak '.self::TITLE_MAX.' karakter.';
        } elseif (KisaraAppPushPayload::hasPersonalData($title)) {
            $errors['title'] = 'Judul ikut dikirim lewat push, jadi tidak boleh memuat alamat email atau NIP.';
        }

        if ($body === '') {
            $errors['body'] = 'Isi wajib diisi.';
        } elseif (mb_strlen($body) > self::BODY_MAX) {
            $errors['body'] = 'Isi paling banyak '.self::BODY_MAX.' karakter.';
        }

        if (! in_array($target, self::TARGETS, true)) {
            $errors['target'] = 'Pilih sasaran pengumuman.';
        } elseif ($target === self::TARGET_OPD) {
            $opd = self::opdId($input['opd_id'] ?? null);
            if ($opd === null || ! array_key_exists($opd, $opds)) {
                $errors['opd_id'] = 'Pilih OPD sasaran.';
            }
        }

        return $errors;
    }

    /**
     * Trimmed values; opd_id only for the OPD target. Call after validate().
     *
     * @param  array{title?: mixed, body?: mixed, target?: mixed, opd_id?: mixed}  $input
     * @return array{title: string, body: string, target: string, opd_id: ?int}
     */
    public static function normalize(array $input): array
    {
        $target = (string) ($input['target'] ?? '');

        return [
            'title' => trim((string) ($input['title'] ?? '')),
            'body' => trim((string) ($input['body'] ?? '')),
            'target' => $target,
            'opd_id' => $target === self::TARGET_OPD ? self::opdId($input['opd_id'] ?? null) : null,
        ];
    }

    /** @return string|null  message when the withdraw reason is not acceptable */
    public static function validateReason(string $reason): ?string
    {
        $reason = trim($reason);

        if ($reason === '') {
            return 'Alasan wajib diisi.';
        }

        return mb_strlen($reason) > self::REASON_MAX ? 'Alasan paling banyak '.self::REASON_MAX.' karakter.' : null;
    }

    public static function canWithdraw(string $status): bool
    {
        return $status !== self::STATUS_WITHDRAWN;
    }

    public static function targetLabel(string $target, ?string $opdName): string
    {
        return match ($target) {
            self::TARGET_ALL => 'Semua ASN',
            self::TARGET_PIC => 'PIC layanan',
            self::TARGET_OPD => $opdName !== null && $opdName !== '' ? 'OPD: '.$opdName : 'OPD',
            default => $target,
        };
    }

    /** @return array{label: string, color: string} */
    public static function statusBadge(string $status): array
    {
        return match ($status) {
            self::STATUS_QUEUED => ['label' => 'Antre', 'color' => 'neutral'],
            self::STATUS_SENDING => ['label' => 'Mengirim', 'color' => 'info'],
            self::STATUS_SENT => ['label' => 'Terkirim', 'color' => 'success'],
            self::STATUS_FAILED => ['label' => 'Gagal', 'color' => 'danger'],
            self::STATUS_WITHDRAWN => ['label' => 'Ditarik', 'color' => 'warning'],
            default => ['label' => $status, 'color' => 'neutral'],
        };
    }

    /**
     * Inbox rows for one batch, ready for a bulk insert. `data.id` is the
     * announcement id (the push `id`); the app opens the inbox for this type.
     *
     * @param  list<string>  $subs
     * @param  callable(): string  $uuid
     * @return list<array<string, mixed>>
     */
    public static function inboxRows(array $subs, int $announcementId, string $title, string $body, string $now, callable $uuid): array
    {
        $data = json_encode(['id' => (string) $announcementId], JSON_THROW_ON_ERROR);

        return array_map(fn (string $sub) => [
            'id' => $uuid(),
            'sub' => $sub,
            'type' => self::TOPIC,
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'announcement_id' => $announcementId,
            'created_at' => $now,
        ], array_values($subs));
    }

    // ---- one batch per job execution ---------------------------------------
    //
    // The production queue re-picks a job after 90 s (retry_after), so each
    // execution does one bounded step and dispatches the next one. These
    // decisions make a duplicate or re-picked execution a no-op.

    public const STEP_RUN = 'run';

    public const STEP_STALE = 'stale';

    public const STEP_STOP = 'stop';

    public const NEXT_STORE = 'store';

    public const NEXT_FINISH = 'finish';

    /**
     * Accounts per push job. FCM is one call per device (usually 1 or 2 per
     * account, at most 10), each normally well under a second, so a job of
     * 10 accounts fits its 55 s timeout with room. A very slow FCM can still
     * hit it; the rest of that job then gets no push (at most once).
     */
    public const PUSH_CHUNK = 10;

    /**
     * Whether a send step for `$expectedCursor` should run, read without a
     * lock. STALE: another execution already moved past this cursor.
     */
    public static function gate(?string $status, int $storedCursor, int $expectedCursor): string
    {
        if (! in_array($status, [self::STATUS_QUEUED, self::STATUS_SENDING], true)) {
            return self::STEP_STOP;
        }

        return $storedCursor === $expectedCursor ? self::STEP_RUN : self::STEP_STALE;
    }

    /**
     * Under the announcement row lock: this execution may write the batch
     * after `$expectedCursor` only if nobody did yet and it is still being sent.
     */
    public static function canClaim(string $status, int $storedCursor, int $expectedCursor): bool
    {
        return $status === self::STATUS_SENDING && $storedCursor === $expectedCursor;
    }

    /** @param array{cursor: int, subs: list<string>}|null $chunk  the next page of recipients */
    public static function nextAction(?array $chunk): string
    {
        return $chunk === null ? self::NEXT_FINISH : self::NEXT_STORE;
    }

    /**
     * @param  list<string>  $subs
     * @return list<list<string>>
     */
    public static function pushChunks(array $subs): array
    {
        return array_chunk(array_values($subs), self::PUSH_CHUNK);
    }

    /** A full batch deleted means there may be more rows left. */
    public static function continueWithdraw(int $deleted): bool
    {
        return $deleted >= self::BATCH;
    }

    public static function elapsedMs(?int $startedMs, int $nowMs): int
    {
        return $startedMs === null ? 0 : max(0, $nowMs - $startedMs);
    }

    private static function opdId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }
}
