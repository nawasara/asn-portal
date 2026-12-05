<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\MailNotify;
use Nawasara\AsnPortal\Support\MailNotifyCoalescer;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules behind POST /mail-service/notify: validation, notice text,
 * coalescing window and the route's scope wiring.
 */
class MailNotifyLogicTest extends TestCase
{
    public function test_valid_body_is_normalised(): void
    {
        $r = MailNotify::validate(['mailbox' => '  Budi@Ponorogo.go.id ', 'count' => 3]);
        $this->assertNull($r['error']);
        $this->assertSame(['mailbox' => 'budi@ponorogo.go.id', 'count' => 3], $r['data']);
    }

    public function test_count_bounds_and_types(): void
    {
        foreach ([1, 1000, '5'] as $ok) {
            $this->assertNotNull(MailNotify::validate(['mailbox' => 'a@b.id', 'count' => $ok])['data'], (string) $ok);
        }
        foreach ([0, -1, 1001, 1.5, true, null, 'x', '', [], '1e3'] as $bad) {
            $this->assertNull(MailNotify::validate(['mailbox' => 'a@b.id', 'count' => $bad])['data'], var_export($bad, true));
        }
        $this->assertNull(MailNotify::validate(['mailbox' => 'a@b.id'])['data']);
    }

    public function test_mailbox_must_be_an_email(): void
    {
        foreach ([null, '', '   ', 'not-an-email', 'a@', ['a@b.id'], 12, str_repeat('a', 320).'@b.id'] as $bad) {
            $this->assertNull(MailNotify::validate(['mailbox' => $bad, 'count' => 1])['data'], var_export($bad, true));
        }
    }

    public function test_count_wording(): void
    {
        $this->assertSame('1 email baru di kotak surat Anda', MailNotify::body(1));
        $this->assertSame('12 email baru di kotak surat Anda', MailNotify::body(12));
        $this->assertSame('Email baru', MailNotify::TITLE);
    }

    public function test_topic_data_and_log_domain(): void
    {
        $this->assertSame('mail.new:budi@ponorogo.go.id', MailNotify::topic('Budi@Ponorogo.go.id'));
        // No `id`: the push then carries the inbox row id (SR-02). The inbox
        // row's type (mail.new:<address>) still names the mailbox for the app.
        $this->assertSame(['type' => 'mail'], MailNotify::data());
        $this->assertSame('ponorogo.go.id', MailNotify::domain('budi@ponorogo.go.id'));
        $this->assertStringNotContainsString('budi', MailNotify::domain('budi@ponorogo.go.id'));
        $this->assertSame('', MailNotify::domain('nodomain'));
    }

    public function test_masked_address_keeps_first_letter_and_domain_only(): void
    {
        $this->assertSame('b***@ponorogo.go.id', MailNotify::mask('budi.santoso@ponorogo.go.id'));
        $this->assertSame('a***@b.id', MailNotify::mask('a@b.id'));
        $this->assertSame('***', MailNotify::mask('nodomain'));
        $this->assertSame('***', MailNotify::mask('@b.id'));
    }

    public function test_pgp_revoked_log_line_masks_the_mailbox(): void
    {
        $controller = file_get_contents(__DIR__.'/../src/Http/Api/MailServiceController.php');
        preg_match_all('/Log::\w+\([^;]*/', $controller, $calls);
        $this->assertNotEmpty($calls[0]);
        foreach ($calls[0] as $call) {
            if (str_contains($call, "'mailbox'")) {
                $this->assertStringContainsString("'mailbox' => MailNotify::mask(", $call);
            }
        }
        $this->assertStringContainsString("'mailbox' => MailNotify::mask(", $controller);
    }

    public function test_mail_controller_audit_failure_lines_mask_the_mailbox(): void
    {
        $controller = (string) file_get_contents(__DIR__.'/../src/Http/Api/MailController.php');
        preg_match_all('/Log::\w+\([^;]*/', $controller, $calls);
        $withMailbox = array_values(array_filter($calls[0], fn (string $call) => str_contains($call, "'mailbox'")));

        $this->assertCount(2, $withMailbox);
        foreach ($withMailbox as $call) {
            $this->assertStringContainsString("'mailbox' => MailNotify::mask(", $call);
        }
    }

    public function test_second_notice_inside_the_window_is_coalesced_and_one_after_it_is_not(): void
    {
        $now = 1000;
        $store = [];
        $c = new MailNotifyCoalescer(function (string $key, int $ttl) use (&$store, &$now): bool {
            if (isset($store[$key]) && $store[$key] > $now) {
                return false;
            }
            $store[$key] = $now + $ttl;

            return true;
        });

        $this->assertTrue($c->claim('sub-1', 'a@b.id'));
        $now += 299;
        $this->assertFalse($c->claim('sub-1', 'A@B.id'), 'inside 5 minutes, case ignored');
        $now += 2;
        $this->assertTrue($c->claim('sub-1', 'a@b.id'), 'after 5 minutes');
    }

    public function test_window_is_per_sub_and_per_mailbox(): void
    {
        $store = [];
        $c = new MailNotifyCoalescer(function (string $key) use (&$store): bool {
            if (isset($store[$key])) {
                return false;
            }
            $store[$key] = true;

            return true;
        });

        $this->assertTrue($c->claim('sub-1', 'a@b.id'));
        $this->assertTrue($c->claim('sub-2', 'a@b.id'));
        $this->assertTrue($c->claim('sub-1', 'c@b.id'));
        $this->assertFalse($c->claim('sub-1', 'a@b.id'));
    }

    public function test_window_is_five_minutes_and_key_hides_sub_and_address(): void
    {
        $seen = null;
        (new MailNotifyCoalescer(function (string $k, int $ttl) use (&$seen): bool {
            $seen = [$k, $ttl];

            return true;
        }))->claim('sub-1', 'budi@ponorogo.go.id');

        $this->assertSame(300, $seen[1]);
        $this->assertStringNotContainsString('budi', $seen[0]);
        $this->assertStringNotContainsString('sub-1', $seen[0]);
    }

    public function test_notify_route_needs_its_own_scope_and_holdings_routes_keep_theirs(): void
    {
        $routes = file_get_contents(__DIR__.'/../routes/mail-service.php');
        $this->assertMatchesRegularExpression("#'/notify'.*scope:asn-portal\\.mail\\.notify#", $routes);
        $this->assertMatchesRegularExpression("#'/holdings'.*scope:asn-portal\\.mail\\.holdings#", $routes);
        $this->assertMatchesRegularExpression("#'/pgp-revoked'.*scope:asn-portal\\.mail\\.holdings#", $routes);

        $provider = file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString("'asn-portal.mail.notify'", $provider);
        $this->assertStringNotContainsString("'scope:asn-portal.mail.holdings', 'api.log'", $provider, 'no group-wide scope: it would also gate /notify');
    }
}
