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
        $this->assertCount(4, $this->keys([]));
    }

    public function test_duplicate_and_blank_addresses_collapse(): void
    {
        $this->assertCount(5, $this->keys(['a@x.id', 'A@X.id ', '']));
    }

    public function test_defaults_are_on_and_stored_values_override(): void
    {
        $rows = array_column(NotificationTopics::describe([], ['vpn.expiring' => false]), 'enabled', 'key');
        $this->assertFalse($rows['vpn.expiring']);
        $this->assertTrue($rows['pic.alert']);
    }

    public function test_new_login_is_a_locked_row_always_on_even_if_stored_off(): void
    {
        $rows = array_column(NotificationTopics::describe([], ['security.new_login' => false]), null, 'key');
        $this->assertTrue($rows['security.new_login']['enabled']);
        $this->assertTrue($rows['security.new_login']['locked']);
        $this->assertSame('Masuk dari perangkat baru', $rows['security.new_login']['label']);
        $this->assertFalse($rows['vpn.expiring']['locked']);
    }

    public function test_credential_changed_is_not_a_switch_row_but_stays_always_on(): void
    {
        $this->assertNotContains('security.credential_changed', $this->keys());
        $this->assertTrue(NotificationTopics::pushEnabled('security.credential_changed', false));
        $this->assertSame('security', NotificationTopics::channelFor('security.credential_changed'));
    }

    public function test_group_names_match_the_mockup(): void
    {
        $groups = array_values(array_unique(array_column(NotificationTopics::describe(self::MAILBOXES, []), 'group')));
        $this->assertSame(['Keamanan', 'Email baru', 'Layanan', 'Pengumuman'], $groups);
    }

    public function test_only_the_first_row_of_each_group_carries_the_caption(): void
    {
        $rows = NotificationTopics::describe(self::MAILBOXES, []);
        $captions = [];
        foreach ($rows as $row) {
            $captions[$row['group']][] = $row['description'];
        }
        $this->assertSame([
            'Keamanan' => ['Selalu aktif. Kabar saat akun Anda dipakai masuk dari perangkat atau jaringan yang belum dikenal.'],
            'Email baru' => ['Tanpa pengirim dan subjek.', null],
            'Layanan' => ['VPN hampir habis dan layanan yang Anda pegang.', null],
            'Pengumuman' => ['Dari Diskominfo.'],
        ], $captions);
    }

    public function test_mailbox_rows_are_labelled_with_the_address(): void
    {
        $rows = array_column(NotificationTopics::describe(self::MAILBOXES, []), null, 'key');
        $this->assertSame('budi@ponorogo.go.id', $rows['mail.new:budi@ponorogo.go.id']['label']);
        $this->assertNull($rows['mail.new:diskominfo@ponorogo.go.id']['description']);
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
        $this->assertSame('topic_locked', NotificationTopics::validate(['security.new_login' => false], [])['code']);
    }

    public function test_credential_changed_is_an_unknown_switch(): void
    {
        $this->assertSame('unknown_topic', NotificationTopics::validate(['security.credential_changed' => false], [])['code']);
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
