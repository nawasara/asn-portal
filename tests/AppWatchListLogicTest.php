<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Support\AppWatchList;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules behind GET /mail-service/app-watch-list: which mailboxes have
 * at least one holder with an active app device and the mail.new switch on.
 */
class AppWatchListLogicTest extends TestCase
{
    private const DEVICES = [
        ['sub' => 'sub-a', 'nip' => '111'],
        ['sub' => 'sub-b', 'nip' => '222'],
    ];

    public function test_personal_mailbox_of_a_device_holder_is_listed(): void
    {
        $list = AppWatchList::build(self::DEVICES, ['Own@X.id' => ['111'], 'z@x.id' => ['999']], [], []);
        $this->assertSame(['own@x.id'], $list);
    }

    public function test_mailbox_linked_to_several_nips_is_shared_and_never_listed(): void
    {
        $list = AppWatchList::build(self::DEVICES, ['shared@x.id' => ['111', '222'], 'own@x.id' => ['222']], [], []);
        $this->assertSame(['own@x.id'], $list);
    }

    public function test_registry_email_asset_is_shared_even_with_one_link(): void
    {
        $list = AppWatchList::build(self::DEVICES, ['opd@x.id' => ['111'], 'own@x.id' => ['111']], ['OPD@x.id'], []);
        $this->assertSame(['own@x.id'], $list);
    }

    public function test_switch_off_is_per_mailbox_and_per_holder(): void
    {
        $off = ['sub-a' => ['mail.new:a@x.id']];
        $list = AppWatchList::build(self::DEVICES, ['a@x.id' => ['111'], 'b@x.id' => ['111'], 'c@x.id' => ['222']], [], $off);
        $this->assertSame(['b@x.id', 'c@x.id'], $list);
    }

    public function test_a_second_device_of_the_same_nip_keeps_the_mailbox_when_one_holder_switch_is_off(): void
    {
        $devices = [['sub' => 'sub-a', 'nip' => '111'], ['sub' => 'sub-a2', 'nip' => '111']];
        $list = AppWatchList::build($devices, ['a@x.id' => ['111']], [], ['sub-a' => ['mail.new:a@x.id']]);
        $this->assertSame(['a@x.id'], $list);
    }

    public function test_no_devices_or_device_without_nip_means_empty_list(): void
    {
        $this->assertSame([], AppWatchList::build([], ['a@x.id' => ['111']], [], []));
        $this->assertSame([], AppWatchList::build([['sub' => 'sub-c', 'nip' => null]], ['a@x.id' => ['111']], [], []));
    }

    public function test_duplicate_links_do_not_make_a_mailbox_shared(): void
    {
        $this->assertSame(['a@x.id'], AppWatchList::build(self::DEVICES, ['a@x.id' => ['111', '111']], [], []));
    }

    public function test_response_has_only_mailboxes_and_timestamp(): void
    {
        $body = AppWatchList::response(['a@x.id'], '2026-12-05T10:00:00+00:00');
        $this->assertSame(['data' => ['mailboxes' => ['a@x.id'], 'generated_at' => '2026-12-05T10:00:00+00:00']], $body);
    }

    public function test_route_uses_the_notify_scope(): void
    {
        $routes = (string) file_get_contents(__DIR__.'/../routes/mail-service.php');
        $this->assertMatchesRegularExpression("#'/app-watch-list'.*scope:asn-portal\.mail\.notify#", $routes);
    }
}
