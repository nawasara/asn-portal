<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppNotifier;
use Nawasara\AsnPortal\Support\KisaraAppAnnouncement as Rules;
use Nawasara\AsnPortal\Support\KisaraAppPushPayload;
use PHPUnit\Framework\TestCase;

/**
 * Announcements from the admin (FR-19): input rules, inbox rows, who gets a
 * push, the one-batch-per-execution decisions of the send and withdraw
 * jobs, job timeouts, and the permission gate on every Livewire entry point.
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

    // ---- one batch per job execution ----------------------------------------

    public function test_a_step_runs_only_for_its_own_cursor_while_the_announcement_is_live(): void
    {
        $this->assertSame(Rules::STEP_RUN, Rules::gate(Rules::STATUS_QUEUED, 0, 0));
        $this->assertSame(Rules::STEP_RUN, Rules::gate(Rules::STATUS_SENDING, 1000, 1000));
    }

    public function test_a_step_behind_the_stored_cursor_is_stale(): void
    {
        // A duplicate or re-picked execution: another one already claimed this batch.
        $this->assertSame(Rules::STEP_STALE, Rules::gate(Rules::STATUS_SENDING, 2000, 1000));
        $this->assertSame(Rules::STEP_STALE, Rules::gate(Rules::STATUS_QUEUED, 0, 1000));
    }

    public function test_a_step_stops_for_a_finished_withdrawn_failed_or_missing_announcement(): void
    {
        foreach ([Rules::STATUS_SENT, Rules::STATUS_WITHDRAWN, Rules::STATUS_FAILED, null] as $status) {
            $this->assertSame(Rules::STEP_STOP, Rules::gate($status, 1000, 1000), (string) $status);
        }
    }

    public function test_a_batch_is_claimed_only_while_sending_and_at_the_expected_cursor(): void
    {
        $this->assertTrue(Rules::canClaim(Rules::STATUS_SENDING, 1000, 1000));
        $this->assertFalse(Rules::canClaim(Rules::STATUS_SENDING, 2000, 1000), 'already claimed by another execution');
        $this->assertFalse(Rules::canClaim(Rules::STATUS_WITHDRAWN, 1000, 1000), 'withdrawn while this step was reading');
        $this->assertFalse(Rules::canClaim(Rules::STATUS_QUEUED, 0, 0), 'must have been started first');
    }

    public function test_no_more_recipients_means_finish_otherwise_store(): void
    {
        $this->assertSame(Rules::NEXT_FINISH, Rules::nextAction(null));
        $this->assertSame(Rules::NEXT_STORE, Rules::nextAction(['cursor' => 7, 'subs' => ['a']]));
        // A page whose subs were all filtered out still advances the cursor.
        $this->assertSame(Rules::NEXT_STORE, Rules::nextAction(['cursor' => 7, 'subs' => []]));
    }

    public function test_push_is_split_into_small_jobs(): void
    {
        $subs = array_map(fn ($i) => 's'.$i, range(1, Rules::PUSH_CHUNK * 2 + 3));
        $chunks = Rules::pushChunks($subs);

        $this->assertCount(3, $chunks);
        $this->assertCount(Rules::PUSH_CHUNK, $chunks[0]);
        $this->assertCount(3, $chunks[2]);
        $this->assertSame([], Rules::pushChunks([]));
    }

    public function test_withdraw_continues_only_after_a_full_batch(): void
    {
        $this->assertTrue(Rules::continueWithdraw(Rules::BATCH));
        $this->assertFalse(Rules::continueWithdraw(Rules::BATCH - 1));
        $this->assertFalse(Rules::continueWithdraw(0));
    }

    public function test_elapsed_ms_is_never_negative_and_zero_without_a_start(): void
    {
        $this->assertSame(1500, Rules::elapsedMs(1_000, 2_500));
        $this->assertSame(0, Rules::elapsedMs(2_500, 1_000));
        $this->assertSame(0, Rules::elapsedMs(null, 1_000));
    }

    public function test_every_announcement_job_stays_well_under_the_queue_retry_after(): void
    {
        // Production queue: retry_after 90, worker --timeout=120. A job running
        // longer is picked up again while still running.
        foreach ([
            \Nawasara\AsnPortal\Jobs\SendAnnouncementJob::class,
            \Nawasara\AsnPortal\Jobs\WithdrawAnnouncementJob::class,
            \Nawasara\AsnPortal\Jobs\PushAnnouncementJob::class,
        ] as $job) {
            $timeout = (new \ReflectionClass($job))->getProperty('timeout')->getDefaultValue();
            $this->assertLessThanOrEqual(55, $timeout, $job);
        }
    }

    public function test_a_push_job_is_never_retried(): void
    {
        // A retried push would show the same announcement twice on a phone.
        $this->assertSame(1, (new \ReflectionClass(\Nawasara\AsnPortal\Jobs\PushAnnouncementJob::class))->getProperty('tries')->getDefaultValue());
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
