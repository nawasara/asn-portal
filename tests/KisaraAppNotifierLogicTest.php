<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;
use Nawasara\AsnPortal\Services\KisaraApp\PushBatch;
use Nawasara\AsnPortal\Services\KisaraApp\PushNotConfigured;
use Nawasara\AsnPortal\Services\KisaraApp\PushSendFailed;
use Nawasara\AsnPortal\Services\KisaraApp\PushSender;
use Nawasara\AsnPortal\Support\KisaraAppPushPayload;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Pure rules behind KisaraAppNotifier: switch and channel decisions, the push
 * payload, and the per-batch send loop (with a fake sender and logger).
 */
class KisaraAppNotifierLogicTest extends TestCase
{
    public function test_switch_off_means_no_push_but_default_and_missing_row_mean_push(): void
    {
        $this->assertFalse(NotificationTopics::pushEnabled('announcement', false));
        $this->assertTrue(NotificationTopics::pushEnabled('announcement', true));
        $this->assertTrue(NotificationTopics::pushEnabled('announcement', null));
        $this->assertTrue(NotificationTopics::pushEnabled('mail.new:budi@ponorogo.go.id', null));
        $this->assertFalse(NotificationTopics::pushEnabled('mail.new:budi@ponorogo.go.id', false));
    }

    public function test_locked_topic_and_test_notification_ignore_a_stored_off(): void
    {
        $this->assertTrue(NotificationTopics::pushEnabled('security.credential_changed', false));
        $this->assertTrue(NotificationTopics::pushEnabled('security.new_login', false));
        $this->assertTrue(NotificationTopics::pushEnabled(NotificationTopics::TEST, false));
    }

    public function test_unknown_topic_never_pushes(): void
    {
        $this->assertFalse(NotificationTopics::pushEnabled('made.up', true));
        $this->assertFalse(NotificationTopics::pushEnabled('security.unknown', null));
        $this->assertFalse(NotificationTopics::pushEnabled('mail.new:', null));
    }

    public function test_channel_id_per_topic(): void
    {
        $this->assertSame('security', NotificationTopics::channelFor('security.new_login'));
        $this->assertSame('security', NotificationTopics::channelFor('security.credential_changed'));
        $this->assertSame('email', NotificationTopics::channelFor('mail.new:budi@ponorogo.go.id'));
        $this->assertSame('services', NotificationTopics::channelFor('vpn.expiring'));
        $this->assertSame('services', NotificationTopics::channelFor('pic.alert'));
        $this->assertSame('announcements', NotificationTopics::channelFor('announcement'));
        $this->assertSame('services', NotificationTopics::channelFor('test'));
        $this->assertNull(NotificationTopics::channelFor('made.up'));
    }

    public function test_every_listed_topic_has_a_channel(): void
    {
        foreach (array_keys(NotificationTopics::TOPICS) as $key) {
            $this->assertNotNull(NotificationTopics::channelFor($key), $key);
        }
    }

    public function test_visible_push_data_is_only_type_and_string_id(): void
    {
        $this->assertSame(['type' => 'pic.alert', 'id' => 'srv-9'], KisaraAppPushPayload::visible('pic.alert', 'srv-9', 'inbox-1'));
        $this->assertSame(['type' => 'announcement', 'id' => 'inbox-1'], KisaraAppPushPayload::visible('announcement', null, 'inbox-1'));
        $this->assertSame(['type' => 'announcement', 'id' => 'inbox-1'], KisaraAppPushPayload::visible('announcement', '', 'inbox-1'));
    }

    public function test_data_only_payload_casts_to_strings_and_drops_non_scalars(): void
    {
        $out = KisaraAppPushPayload::dataOnly('session.revoked', ['sid' => 12, 'nested' => ['x'], 'ok' => true, 'type' => 'spoof']);

        $this->assertSame(['sid' => '12', 'ok' => '1', 'type' => 'session.revoked'], $out);
    }

    public function test_batch_sends_to_every_token_and_logs_started_and_completed(): void
    {
        $sender = new FakeSender();
        $log = new MemoryLogger();

        $r = PushBatch::run($sender, $log, 'notification', ['t1', 't2', 't3'], 'Judul', 'Isi', ['type' => 'x', 'id' => '1'], 'services', fn () => null);

        $this->assertSame(['count' => 3, 'sent' => 3, 'failed' => [], 'skipped' => false], $r);
        $this->assertSame(['t1', 't2', 't3'], array_column($sender->calls, 'token'));
        $this->assertSame('services', $sender->calls[0]['channel']);
        $this->assertSame(['kisara_app.push.started', 'kisara_app.push.completed'], array_column($log->lines, 'message'));
        $completed = $log->lines[1]['context'];
        $this->assertSame(3, $completed['sent']);
        $this->assertArrayHasKey('duration_ms', $completed);
    }

    public function test_dead_token_is_forgotten_and_counted_others_still_sent(): void
    {
        $sender = new FakeSender();
        $sender->fail = ['t2' => new PushSendFailed('unregistered', true), 't3' => new PushSendFailed('unavailable')];
        $forgotten = [];

        $r = PushBatch::run($sender, new MemoryLogger(), 'notification', ['t1', 't2', 't3'], 'a', 'b', [], null, function (string $t) use (&$forgotten) {
            $forgotten[] = $t;
        });

        $this->assertSame(1, $r['sent']);
        $this->assertSame(['unregistered' => 1, 'unavailable' => 1], $r['failed']);
        $this->assertSame(['t2'], $forgotten);
    }

    public function test_not_ready_provider_skips_the_batch_with_one_warning(): void
    {
        $sender = new FakeSender();
        $sender->ready = false;
        $log = new MemoryLogger();

        $r = PushBatch::run($sender, $log, 'notification', ['t1', 't2'], 'a', 'b', [], null, fn () => null);

        $this->assertTrue($r['skipped']);
        $this->assertSame([], $sender->calls);
        $this->assertSame(1, count(array_filter($log->lines, fn ($l) => $l['level'] === 'warning')));
    }

    public function test_provider_that_turns_out_unconfigured_mid_send_aborts_with_one_warning(): void
    {
        $sender = new FakeSender();
        $sender->fail = ['t1' => new PushNotConfigured('x')];
        $log = new MemoryLogger();

        $r = PushBatch::run($sender, $log, 'notification', ['t1', 't2'], 'a', 'b', [], null, fn () => null);

        $this->assertTrue($r['skipped']);
        $this->assertSame(1, count($sender->calls));
        $this->assertSame(1, count(array_filter($log->lines, fn ($l) => $l['level'] === 'warning')));
    }

    public function test_unexpected_exception_is_counted_not_thrown(): void
    {
        $sender = new FakeSender();
        $sender->fail = ['t1' => new \LogicException('boom')];

        $r = PushBatch::run($sender, new MemoryLogger(), 'data', ['t1', 't2'], null, null, ['type' => 'session.revoked'], null, fn () => null);

        $this->assertSame(1, $r['sent']);
        $this->assertSame(['error' => 1], $r['failed']);
    }

    public function test_failure_in_forgetting_a_token_does_not_escape(): void
    {
        $sender = new FakeSender();
        $sender->fail = ['t1' => new PushSendFailed('unregistered', true)];

        $r = PushBatch::run($sender, new MemoryLogger(), 'notification', ['t1'], 'a', 'b', [], null, function () {
            throw new \RuntimeException('db down');
        });

        $this->assertSame(['unregistered' => 1], $r['failed']);
    }

    public function test_no_tokens_logs_nothing(): void
    {
        $log = new MemoryLogger();

        $r = PushBatch::run(new FakeSender(), $log, 'notification', [], 'a', 'b', [], null, fn () => null);

        $this->assertSame(0, $r['count']);
        $this->assertSame([], $log->lines);
    }

    public function test_logs_never_contain_tokens_or_message_text(): void
    {
        $sender = new FakeSender();
        $sender->fail = ['SECRET-TOKEN-2' => new PushSendFailed('unregistered', true)];
        $log = new MemoryLogger();

        PushBatch::run($sender, $log, 'notification', ['SECRET-TOKEN-1', 'SECRET-TOKEN-2'], 'Judul rahasia', 'Isi rahasia', [], null, fn () => null);

        $dump = json_encode($log->lines);
        $this->assertStringNotContainsString('SECRET-TOKEN', $dump);
        $this->assertStringNotContainsString('rahasia', $dump);
    }
}

class FakeSender implements PushSender
{
    public bool $ready = true;

    /** @var array<string, \Throwable> */
    public array $fail = [];

    /** @var list<array{token: string, channel: ?string}> */
    public array $calls = [];

    public function isReady(): bool
    {
        return $this->ready;
    }

    public function send(string $token, ?string $title, ?string $body, array $data, ?string $channelId): void
    {
        $this->calls[] = ['token' => $token, 'channel' => $channelId];
        if (isset($this->fail[$token])) {
            throw $this->fail[$token];
        }
    }
}

class MemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}
