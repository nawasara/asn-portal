<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\AnnouncementFanOut;
use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppNotifier;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;
use Nawasara\AsnPortal\Support\KisaraAppPushPayload;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Announcements from the admin (FR-19): input rules, inbox rows, who gets a
 * push, the batched fan-out loop and its log lines, and the permission gate
 * on every Livewire entry point.
 */
class KisaraAppAnnouncementLogicTest extends TestCase
{
    private const OPDS = [7 => 'Dinas Contoh', 9 => 'Badan Contoh'];

    private function input(array $override = []): array
    {
        return $override + ['title' => 'Pemeliharaan layanan', 'body' => 'Layanan surel berhenti sebentar malam ini.', 'target' => Rules::TARGET_ALL, 'opd_id' => null];
    }

    // ---- input rules ------------------------------------------------------

    public function test_valid_input_for_every_target_passes(): void
    {
        $this->assertSame([], Rules::validate($this->input(), self::OPDS));
        $this->assertSame([], Rules::validate($this->input(['target' => Rules::TARGET_PIC]), self::OPDS));
        $this->assertSame([], Rules::validate($this->input(['target' => Rules::TARGET_OPD, 'opd_id' => '7']), self::OPDS));
    }

    public function test_title_is_required_and_at_most_60_characters(): void
    {
        $this->assertArrayHasKey('title', Rules::validate($this->input(['title' => '   ']), self::OPDS));
        $this->assertArrayHasKey('title', Rules::validate($this->input(['title' => str_repeat('a', 61)]), self::OPDS));
        // Characters, not bytes.
        $this->assertSame([], Rules::validate($this->input(['title' => str_repeat('é', 60)]), self::OPDS));
    }

    public function test_body_is_required_and_at_most_500_characters(): void
    {
        $this->assertArrayHasKey('body', Rules::validate($this->input(['body' => '']), self::OPDS));
        $this->assertArrayHasKey('body', Rules::validate($this->input(['body' => str_repeat('b', 501)]), self::OPDS));
        $this->assertSame([], Rules::validate($this->input(['body' => str_repeat('b', 500)]), self::OPDS));
    }

    public function test_title_with_an_email_address_or_nip_is_rejected_because_it_goes_out_by_push(): void
    {
        $this->assertArrayHasKey('title', Rules::validate($this->input(['title' => 'Hubungi admin@example.test']), self::OPDS));
        $this->assertArrayHasKey('title', Rules::validate($this->input(['title' => 'NIP 199001012015011001']), self::OPDS));
        // The body stays in the inbox (read over the API), so it may carry a contact address.
        $this->assertSame([], Rules::validate($this->input(['body' => 'Tanya ke helpdesk@example.test']), self::OPDS));
    }

    public function test_unknown_target_is_rejected(): void
    {
        $this->assertArrayHasKey('target', Rules::validate($this->input(['target' => 'everyone']), self::OPDS));
    }

    public function test_opd_target_needs_a_known_opd(): void
    {
        $this->assertArrayHasKey('opd_id', Rules::validate($this->input(['target' => Rules::TARGET_OPD, 'opd_id' => null]), self::OPDS));
        $this->assertArrayHasKey('opd_id', Rules::validate($this->input(['target' => Rules::TARGET_OPD, 'opd_id' => '99']), self::OPDS));
        $this->assertArrayHasKey('opd_id', Rules::validate($this->input(['target' => Rules::TARGET_OPD, 'opd_id' => '7x']), self::OPDS));
    }

    public function test_opd_is_ignored_for_other_targets(): void
    {
        $this->assertNull(Rules::normalize($this->input(['target' => Rules::TARGET_ALL, 'opd_id' => '7']))['opd_id']);
        $this->assertSame(7, Rules::normalize($this->input(['target' => Rules::TARGET_OPD, 'opd_id' => '7']))['opd_id']);
        $this->assertSame('Pemeliharaan layanan', Rules::normalize($this->input(['title' => '  Pemeliharaan layanan  ']))['title']);
    }

    public function test_withdraw_reason_is_required_and_at_most_200_characters(): void
    {
        $this->assertNotNull(Rules::validateReason(' '));
        $this->assertNotNull(Rules::validateReason(str_repeat('r', 201)));
        $this->assertNull(Rules::validateReason('Salah sasaran OPD.'));
    }

    // ---- status -----------------------------------------------------------

    public function test_anything_not_yet_withdrawn_can_be_withdrawn(): void
    {
        foreach ([Rules::STATUS_QUEUED, Rules::STATUS_SENDING, Rules::STATUS_SENT, Rules::STATUS_FAILED] as $status) {
            $this->assertTrue(Rules::canWithdraw($status), $status);
        }
        $this->assertFalse(Rules::canWithdraw(Rules::STATUS_WITHDRAWN));
    }

    public function test_target_label_names_the_opd(): void
    {
        $this->assertSame('Semua ASN', Rules::targetLabel(Rules::TARGET_ALL, null));
        $this->assertSame('PIC layanan', Rules::targetLabel(Rules::TARGET_PIC, null));
        $this->assertSame('OPD: Dinas Contoh', Rules::targetLabel(Rules::TARGET_OPD, 'Dinas Contoh'));
        $this->assertSame('OPD', Rules::targetLabel(Rules::TARGET_OPD, null));
    }

    // ---- inbox rows -------------------------------------------------------

    public function test_inbox_rows_carry_the_announcement_and_its_id(): void
    {
        $n = 0;
        $rows = Rules::inboxRows(['sub-a', 'sub-b'], 42, 'Judul', 'Isi', '2026-12-05 08:00:00', function () use (&$n) {
            return 'uuid-'.(++$n);
        });

        $this->assertCount(2, $rows);
        $this->assertSame([
            'id' => 'uuid-1',
            'sub' => 'sub-a',
            'type' => 'announcement',
            'title' => 'Judul',
            'body' => 'Isi',
            'data' => '{"id":"42"}',
            'announcement_id' => 42,
            'created_at' => '2026-12-05 08:00:00',
        ], $rows[0]);
        $this->assertSame('sub-b', $rows[1]['sub']);
        $this->assertSame('uuid-2', $rows[1]['id']);
    }

    // ---- push -------------------------------------------------------------

    public function test_push_carries_the_title_only_never_the_admin_typed_body(): void
    {
        $push = KisaraAppPushPayload::forNotification(Rules::TOPIC, 'Pemeliharaan layanan', Rules::PUSH_BODY, ['id' => '42'], '');

        $this->assertSame('Pemeliharaan layanan', $push['title']);
        $this->assertSame(Rules::PUSH_BODY, $push['body']);
        $this->assertSame(['type' => 'announcement', 'id' => '42'], $push['data']);
        $this->assertFalse(KisaraAppPushPayload::hasPersonalData(Rules::PUSH_BODY));
    }

    public function test_tokens_go_only_to_subs_whose_announcement_switch_is_on(): void
    {
        $devices = [
            ['sub' => 'on', 'fcm_token' => 't-on'],
            ['sub' => 'default', 'fcm_token' => 't-default'],
            ['sub' => 'off', 'fcm_token' => 't-off'],
        ];

        $tokens = KisaraAppNotifier::selectTokens('announcement', $devices, ['on' => true, 'off' => false]);

        $this->assertSame(['t-on', 't-default'], $tokens);
    }

    public function test_tokens_are_capped_per_account(): void
    {
        $devices = [];
        for ($i = 0; $i < \Nawasara\AsnPortal\Support\KisaraAppDevice::MAX_PER_SUB + 3; $i++) {
            $devices[] = ['sub' => 'many', 'fcm_token' => 't'.$i];
        }

        $this->assertCount(\Nawasara\AsnPortal\Support\KisaraAppDevice::MAX_PER_SUB, KisaraAppNotifier::selectTokens('announcement', $devices, []));
    }

    public function test_no_tokens_for_a_topic_without_a_channel(): void
    {
        $this->assertSame([], KisaraAppNotifier::selectTokens('made.up', [['sub' => 'a', 'fcm_token' => 't']], []));
    }

    // ---- fan-out ----------------------------------------------------------

    /** @param list<list<string>> $chunks */
    private function chunker(array $chunks): callable
    {
        return function (int $after) use ($chunks) {
            // Cursor = 1-based index of the last chunk handed out.
            return $chunks[$after] ?? null ? ['cursor' => $after + 1, 'subs' => $chunks[$after]] : null;
        };
    }

    public function test_fan_out_stores_and_pushes_every_batch_and_logs_the_lifecycle(): void
    {
        $log = new AnnouncementTestLogger;
        $stored = [];
        $pushed = [];

        $result = AnnouncementFanOut::run(
            $log, 42, 0,
            $this->chunker([['a', 'b'], ['c']]),
            function (array $subs, int $cursor) use (&$stored) {
                $stored[] = [$subs, $cursor];

                return $subs;
            },
            function (array $subs) use (&$pushed) {
                $pushed[] = $subs;
            },
            ['target' => 'all'],
        );

        $this->assertSame(['count' => 3, 'batches' => 2, 'withdrawn' => false], $result);
        $this->assertSame([[['a', 'b'], 1], [['c'], 2]], $stored);
        $this->assertSame([['a', 'b'], ['c']], $pushed);

        $this->assertSame(['kisara_app.announcement.send.started', 'kisara_app.announcement.send.completed'], $log->messages());
        $completed = $log->records[1]['context'];
        $this->assertSame(42, $completed['announcement_id']);
        $this->assertSame('all', $completed['target']);
        $this->assertSame(3, $completed['count']);
        $this->assertArrayHasKey('duration_ms', $completed);
    }

    public function test_fan_out_resumes_after_the_stored_cursor(): void
    {
        $seen = [];
        AnnouncementFanOut::run(
            new AnnouncementTestLogger, 42, 1,
            $this->chunker([['a'], ['b'], ['c']]),
            function (array $subs) use (&$seen) {
                $seen = array_merge($seen, $subs);

                return $subs;
            },
            fn () => null,
        );

        $this->assertSame(['b', 'c'], $seen);
    }

    public function test_a_resumed_run_logs_the_total_including_earlier_runs(): void
    {
        $log = new AnnouncementTestLogger;
        $result = AnnouncementFanOut::run(
            $log, 42, 1,
            $this->chunker([['a'], ['b', 'c']]),
            fn (array $subs) => $subs,
            fn () => null,
            [],
            1000,
        );

        $this->assertSame(1002, $result['count']);
        $this->assertSame(1002, $log->records[1]['context']['count']);
    }

    public function test_only_newly_inserted_subs_are_pushed_and_counted(): void
    {
        $pushed = [];
        $result = AnnouncementFanOut::run(
            new AnnouncementTestLogger, 42, 0,
            $this->chunker([['a', 'b']]),
            fn (array $subs) => ['b'],
            function (array $subs) use (&$pushed) {
                $pushed[] = $subs;
            },
        );

        $this->assertSame(1, $result['count']);
        $this->assertSame([['b']], $pushed);
    }

    public function test_fan_out_stops_when_the_announcement_was_withdrawn(): void
    {
        $log = new AnnouncementTestLogger;
        $pushed = 0;

        $result = AnnouncementFanOut::run(
            $log, 42, 0,
            $this->chunker([['a'], ['b']]),
            fn () => null,
            function () use (&$pushed) {
                $pushed++;
            },
        );

        $this->assertSame(['count' => 0, 'batches' => 0, 'withdrawn' => true], $result);
        $this->assertSame(0, $pushed);
        $this->assertSame(true, $log->records[1]['context']['withdrawn']);
    }

    public function test_fan_out_logs_failed_once_and_rethrows(): void
    {
        $log = new AnnouncementTestLogger;

        try {
            AnnouncementFanOut::run(
                $log, 42, 0,
                $this->chunker([['a'], ['b']]),
                function (array $subs) {
                    if ($subs === ['b']) {
                        throw new \RuntimeException('database gone');
                    }

                    return $subs;
                },
                fn () => null,
            );
            $this->fail('expected the error to reach the queue');
        } catch (\RuntimeException) {
        }

        $this->assertSame(['kisara_app.announcement.send.started', 'kisara_app.announcement.send.failed'], $log->messages());
        $failed = $log->records[1]['context'];
        $this->assertSame(1, $failed['count']);
        $this->assertSame(\RuntimeException::class, $failed['error']);
        $this->assertArrayHasKey('duration_ms', $failed);
    }

    // ---- permission gate --------------------------------------------------

    public function test_every_announcement_entry_point_checks_the_manage_permission(): void
    {
        $dir = __DIR__.'/../src/Livewire/KisaraApp/Section/';

        foreach (['Announcements.php' => ['mount', 'openWithdraw', 'withdraw'], 'AnnouncementForm.php' => ['mount', 'open', 'send']] as $file => $methods) {
            $source = (string) file_get_contents($dir.$file);
            foreach ($methods as $method) {
                $this->assertMatchesRegularExpression(
                    '/function '.$method.'\([^)]*\)[^{]*\{\s*\$this->authorize\(\'kisara-app\.manage\'\);/',
                    $source,
                    "$file::$method must authorize first",
                );
            }
        }
    }
}

/** Collects log lines so tests can read the lifecycle. */
class AnnouncementTestLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<string> */
    public function messages(): array
    {
        return array_map(fn ($r) => $r['message'], $this->records);
    }
}
