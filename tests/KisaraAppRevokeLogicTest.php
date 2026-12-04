<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppRevoker;
use Nawasara\AsnPortal\Services\KisaraApp\PushSender;
use Nawasara\AsnPortal\Support\KisaraAppRevokeSelection;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/** Device selection for a session revoke, and the push-then-mark order that never fails the revoke. */
class KisaraAppRevokeLogicTest extends TestCase
{
    private function devices(): array
    {
        return [
            ['id' => 1, 'fcm_token' => 'tok-a', 'keycloak_session_id' => 'sid-a', 'revoked_at' => null],
            ['id' => 2, 'fcm_token' => 'tok-b', 'keycloak_session_id' => 'sid-b', 'revoked_at' => null],
            ['id' => 3, 'fcm_token' => 'tok-c', 'keycloak_session_id' => null, 'revoked_at' => null],
            ['id' => 4, 'fcm_token' => 'tok-d', 'keycloak_session_id' => 'sid-a', 'revoked_at' => '2026-12-01'],
        ];
    }

    private function ids(array $rows): array
    {
        return array_column($rows, 'id');
    }

    public function test_by_session_selects_only_active_devices_of_that_session(): void
    {
        $this->assertSame([1], $this->ids(KisaraAppRevokeSelection::bySessions($this->devices(), ['sid-a'])));
    }

    public function test_by_session_with_no_match_selects_nothing(): void
    {
        $this->assertSame([], KisaraAppRevokeSelection::bySessions($this->devices(), ['sid-zzz']));
        $this->assertSame([], KisaraAppRevokeSelection::bySessions($this->devices(), []));
        $this->assertSame([], KisaraAppRevokeSelection::bySessions($this->devices(), ['']));
    }

    public function test_others_selects_everything_but_the_callers_session_and_already_revoked(): void
    {
        $this->assertSame([2, 3], $this->ids(KisaraAppRevokeSelection::exceptSession($this->devices(), 'sid-a')));
    }

    public function test_others_without_a_caller_session_selects_all_active_devices(): void
    {
        $this->assertSame([1, 2, 3], $this->ids(KisaraAppRevokeSelection::exceptSession($this->devices(), null)));
    }

    public function test_others_with_nothing_else_selects_nothing(): void
    {
        $only = [['id' => 1, 'fcm_token' => 't', 'keycloak_session_id' => 'sid-a', 'revoked_at' => null]];

        $this->assertSame([], KisaraAppRevokeSelection::exceptSession($only, 'sid-a'));
    }

    public function test_push_goes_out_before_the_rows_are_marked_revoked(): void
    {
        $events = [];
        $sender = new RevokeFakeSender($events);

        $n = KisaraAppRevoker::apply($sender, new RevokeMemoryLogger(), 'sub-1', KisaraAppRevokeSelection::bySessions($this->devices(), ['sid-a', 'sid-b']),
            function (array $ids) use (&$events) { $events[] = 'mark:'.implode(',', $ids); },
            fn () => null,
        );

        $this->assertSame(2, $n);
        $this->assertSame(['send:tok-a:session.revoked', 'send:tok-b:session.revoked', 'mark:1,2'], $events);
    }

    public function test_push_failure_does_not_break_the_revoke(): void
    {
        $events = [];
        $sender = new RevokeFakeSender($events);
        $sender->explode = true;

        $n = KisaraAppRevoker::apply($sender, new RevokeMemoryLogger(), 'sub-1', $this->devices(),
            function (array $ids) use (&$events) { $events[] = 'mark:'.implode(',', $ids); },
            fn () => null,
        );

        $this->assertSame(4, $n);
        $this->assertContains('mark:1,2,3,4', $events);
    }

    public function test_provider_that_is_not_ready_still_marks_the_rows(): void
    {
        $events = [];
        $sender = new RevokeFakeSender($events);
        $sender->ready = false;

        KisaraAppRevoker::apply($sender, new RevokeMemoryLogger(), 'sub-1', [$this->devices()[0]],
            function (array $ids) use (&$events) { $events[] = 'mark:'.implode(',', $ids); },
            fn () => null,
        );

        $this->assertSame(['mark:1'], $events);
    }

    public function test_nothing_selected_sends_and_marks_nothing(): void
    {
        $events = [];
        $log = new RevokeMemoryLogger();

        $n = KisaraAppRevoker::apply(new RevokeFakeSender($events), $log, 'sub-1', [], function () use (&$events) { $events[] = 'mark'; }, fn () => null);

        $this->assertSame(0, $n);
        $this->assertSame([], $events);
        $this->assertSame([], $log->lines);
    }

    public function test_log_has_sub_and_count_and_never_a_token(): void
    {
        $events = [];
        $log = new RevokeMemoryLogger();

        KisaraAppRevoker::apply(new RevokeFakeSender($events), $log, 'sub-1', [$this->devices()[0]], fn () => null, fn () => null);

        $line = array_values(array_filter($log->lines, fn ($l) => $l['message'] === 'device.revoked'))[0];
        $this->assertSame(['sub' => 'sub-1', 'count' => 1], $line['context']);
        $this->assertStringNotContainsString('tok-a', json_encode($log->lines));
    }
}

class RevokeFakeSender implements PushSender
{
    public bool $ready = true;

    public bool $explode = false;

    public function __construct(private array &$events)
    {
    }

    public function isReady(): bool
    {
        return $this->ready;
    }

    public function send(string $token, ?string $title, ?string $body, array $data, ?string $channelId): void
    {
        if ($this->explode) {
            throw new \RuntimeException('fcm down');
        }
        $this->events[] = 'send:'.$token.':'.($data['type'] ?? '');
    }
}

class RevokeMemoryLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array}> */
    public array $lines = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }
}
