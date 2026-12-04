<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules behind GET/PATCH /kisara-app/notification-preferences.
 */
class KisaraAppNotificationLogicTest extends TestCase
{
    private const MAILBOXES = ['Budi@Ponorogo.go.id', 'diskominfo@ponorogo.go.id'];

    private function keys(array $mailboxes = self::MAILBOXES): array
    {
        return array_column(NotificationTopics::describe($mailboxes, []), 'key');
    }

    public function test_phase_one_topics_and_one_mail_row_per_owned_mailbox(): void
    {
        $this->assertSame([
            'security.new_login',
            'security.credential_changed',
            'mail.new:budi@ponorogo.go.id',
            'mail.new:diskominfo@ponorogo.go.id',
            'vpn.expiring',
            'pic.alert',
            'announcement',
        ], $this->keys());
    }

    public function test_no_mailboxes_means_no_mail_rows(): void
    {
        $this->assertNotContains('mail.new', $this->keys([]));
        $this->assertCount(5, $this->keys([]));
    }

    public function test_duplicate_and_blank_addresses_collapse(): void
    {
        $this->assertCount(6, $this->keys(['a@x.id', 'A@X.id ', '']));
    }

    public function test_defaults_are_on_and_stored_values_override(): void
    {
        $rows = array_column(NotificationTopics::describe([], ['vpn.expiring' => false]), 'enabled', 'key');
        $this->assertFalse($rows['vpn.expiring']);
        $this->assertTrue($rows['pic.alert']);
    }

    public function test_locked_topic_is_always_on_even_if_stored_off(): void
    {
        $rows = array_column(NotificationTopics::describe([], ['security.credential_changed' => false]), null, 'key');
        $this->assertTrue($rows['security.credential_changed']['enabled']);
        $this->assertTrue($rows['security.credential_changed']['locked']);
        $this->assertFalse($rows['security.new_login']['locked']);
    }

    public function test_row_shape(): void
    {
        $row = NotificationTopics::describe([], [])[0];
        $this->assertSame(['key', 'group', 'label', 'description', 'enabled', 'locked'], array_keys($row));
    }

    public function test_valid_patch_passes(): void
    {
        $this->assertNull(NotificationTopics::validate(['vpn.expiring' => false, 'mail.new:budi@ponorogo.go.id' => true], self::MAILBOXES));
        $this->assertNull(NotificationTopics::validate([], self::MAILBOXES));
    }

    public function test_locked_topic_is_rejected(): void
    {
        $this->assertSame('topic_locked', NotificationTopics::validate(['security.credential_changed' => false], [])['code']);
    }

    public function test_unknown_key_is_rejected(): void
    {
        $this->assertSame('unknown_topic', NotificationTopics::validate(['nope' => true], [])['code']);
        $this->assertSame('unknown_topic', NotificationTopics::validate(['mail.new' => true], self::MAILBOXES)['code']);
    }

    public function test_mail_key_of_a_mailbox_the_caller_does_not_own_is_unknown(): void
    {
        $this->assertSame('unknown_topic', NotificationTopics::validate(['mail.new:other@ponorogo.go.id' => false], self::MAILBOXES)['code']);
    }

    public function test_non_boolean_value_is_rejected(): void
    {
        foreach ([0, 1, 'false', null, []] as $bad) {
            $this->assertSame('invalid_value', NotificationTopics::validate(['vpn.expiring' => $bad], [])['code']);
        }
    }

    public function test_unknown_wins_over_invalid_value(): void
    {
        $this->assertSame('unknown_topic', NotificationTopics::validate(['nope' => 'x'], [])['code']);
    }
}
