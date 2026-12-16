<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

/**
 * The single place that defines Kisara Mobile notification topics. A later
 * task adds a topic by adding one entry to TOPICS.
 *
 * Only topics that something actually sends are listed: a switch that
 * changes nothing teaches people the settings are meaningless.
 *
 * `mail.new` is per mailbox: the key is `mail.new:<address>`, and it exists
 * only for mailboxes the caller owns. Pure logic, no framework.
 */
final class NotificationTopics
{
    public const MAIL_NEW = 'mail.new';

    /** Test notification from POST /notifications/test: no switch, always pushed. */
    public const TEST = 'test';

    /**
     * Order here is the order of groups and rows on the screen. Only the
     * first row of a group carries the group caption (see GROUP_CAPTIONS).
     *
     * @var array<string, array{group: string, label: string, default: bool, locked: bool}>
     */
    public const TOPICS = [
        'security.new_login' => [
            'group' => 'Keamanan',
            'label' => 'Masuk dari perangkat baru',
            'default' => true,
            'locked' => true,
        ],
        'vpn.expiring' => [
            'group' => 'Layanan',
            'label' => 'VPN hampir habis',
            'default' => true,
            'locked' => false,
        ],
        'pic.alert' => [
            'group' => 'Layanan',
            'label' => 'Layanan yang Anda pegang',
            'default' => true,
            'locked' => false,
        ],
        'announcement' => [
            'group' => 'Pengumuman',
            'label' => 'Pengumuman',
            'default' => true,
            'locked' => false,
        ],
    ];

    /**
     * Always-on security topics the notifier sends but the screen does not
     * list as a switch. Never filtered by preferences, never patchable.
     *
     * @var list<string>
     */
    public const HIDDEN_LOCKED = ['security.credential_changed', 'security.login_approval', 'security.tte_expiring'];

    public const MAIL_GROUP = 'Email baru';

    /** One caption per group, shown once under the group header (mockup v0.2 screen 10). */
    public const GROUP_CAPTIONS = [
        'Keamanan' => 'Selalu aktif. Kabar saat akun Anda dipakai masuk dari perangkat atau jaringan yang belum dikenal.',
        self::MAIL_GROUP => 'Tanpa pengirim dan subjek.',
        'Layanan' => 'VPN hampir habis dan layanan yang Anda pegang.',
        'Pengumuman' => 'Dari Diskominfo.',
    ];

    /** Where the mailbox rows sit among the groups (after security). */
    private const MAIL_AFTER = 'security.new_login';

    /**
     * Android notification channel id the app creates for a topic, or null
     * for a topic nothing knows (inbox only, no push).
     */
    public static function channelFor(string $topic): ?string
    {
        return match (true) {
            str_starts_with($topic, 'security.') && (isset(self::TOPICS[$topic]) || in_array($topic, self::HIDDEN_LOCKED, true)) => 'security',
            str_starts_with($topic, self::MAIL_NEW.':') && strlen($topic) > strlen(self::MAIL_NEW) + 1 => 'email',
            $topic === 'vpn.expiring', $topic === 'pic.alert', $topic === self::TEST => 'services',
            $topic === 'announcement' => 'announcements',
            default => null,
        };
    }

    /**
     * Whether a push goes out. `$stored` is the saved switch or null when
     * there is no row (then the topic default applies). A locked topic and
     * the test notification are always on; an unknown topic never pushes.
     */
    public static function pushEnabled(string $topic, ?bool $stored): bool
    {
        if ($topic === self::TEST) {
            return true;
        }
        if (self::channelFor($topic) === null) {
            return false;
        }

        if (in_array($topic, self::HIDDEN_LOCKED, true)) {
            return true;
        }

        $def = self::TOPICS[$topic] ?? null;
        if ($def !== null && $def['locked']) {
            return true;
        }

        return $stored ?? ($def['default'] ?? true);
    }

    public static function mailKey(string $address): string
    {
        return self::MAIL_NEW.':'.strtolower(trim($address));
    }

    /**
     * Every switch the caller has, in screen order.
     *
     * @param  list<string>  $mailboxes  addresses the caller owns
     * @return array<string, array{group: string, label: string, default: bool, locked: bool}>
     */
    public static function switches(array $mailboxes): array
    {
        $mail = [];
        foreach (array_unique(array_map(fn ($a) => strtolower(trim((string) $a)), $mailboxes)) as $address) {
            if ($address === '') {
                continue;
            }
            $mail[self::mailKey($address)] = [
                'group' => self::MAIL_GROUP,
                'label' => $address,
                'default' => true,
                'locked' => false,
            ];
        }

        $out = [];
        foreach (self::TOPICS as $key => $def) {
            $out[$key] = $def;
            if ($key === self::MAIL_AFTER) {
                $out += $mail;
            }
        }

        return $out;
    }

    /**
     * Screen shape: the first row of each group carries the group caption,
     * the others have a null description. Stored values sit on top of defaults; a locked topic is
     * always on whatever is stored.
     *
     * @param  list<string>  $mailboxes
     * @param  array<string, bool>  $stored
     * @return list<array{key: string, group: string, label: string, description: ?string, enabled: bool, locked: bool}>
     */
    public static function describe(array $mailboxes, array $stored): array
    {
        $out = [];
        $captioned = [];
        foreach (self::switches($mailboxes) as $key => $def) {
            $first = ! isset($captioned[$def['group']]);
            $captioned[$def['group']] = true;
            $out[] = [
                'key' => $key,
                'group' => $def['group'],
                'label' => $def['label'],
                'description' => $first ? (self::GROUP_CAPTIONS[$def['group']] ?? null) : null,
                'enabled' => $def['locked'] ? true : (is_bool($stored[$key] ?? null) ? $stored[$key] : $def['default']),
                'locked' => $def['locked'],
            ];
        }

        return $out;
    }

    /**
     * Check a PATCH body. Unknown keys are rejected, not ignored: an app that
     * misspells a key would believe the choice was saved. A `mail.new:<addr>`
     * key for a mailbox the caller does not own is unknown, so the endpoint
     * cannot be used to probe mailboxes.
     *
     * @param  array<int|string, mixed>  $input
     * @param  list<string>  $mailboxes
     * @return array{code: string, message: string}|null  first error, or null when valid
     */
    public static function validate(array $input, array $mailboxes): ?array
    {
        $switches = self::switches($mailboxes);

        foreach ($input as $key => $value) {
            $key = (string) $key;
            $def = $switches[$key] ?? null;

            if ($def === null) {
                return ['code' => 'unknown_topic', 'message' => 'Pengaturan tidak dikenal.'];
            }
            if ($def['locked']) {
                return ['code' => 'topic_locked', 'message' => $def['label'].' tidak dapat dimatikan.'];
            }
            if (! is_bool($value)) {
                return ['code' => 'invalid_value', 'message' => 'Nilai harus true atau false.'];
            }
        }

        return null;
    }
}
