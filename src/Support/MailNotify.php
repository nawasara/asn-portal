<?php

namespace Nawasara\AsnPortal\Support;

use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;

/**
 * Pure rules of POST /mail-service/notify (FSD FR-15): body validation, the
 * notice text and the log-safe form of a mailbox. No framework, so it is
 * tested without HTTP.
 *
 * The notice never carries a subject, a sender or a message id: Kisara Mail
 * only says "N new emails in this mailbox".
 */
final class MailNotify
{
    public const TITLE = 'Email baru';

    public const MAX_COUNT = 1000;

    public const MAX_ADDRESS_LENGTH = 320;

    /** Same (sub, mailbox) inside this window is coalesced into the first notice. */
    public const WINDOW_SECONDS = 300;

    /**
     * @param  array<string, mixed>  $input
     * @return array{data: array{mailbox: string, count: int}|null, error: ?string}
     */
    public static function validate(array $input): array
    {
        $mailbox = $input['mailbox'] ?? null;
        if (! is_string($mailbox) || trim($mailbox) === '') {
            return ['data' => null, 'error' => 'mailbox is required and must be an email address'];
        }

        $mailbox = strtolower(trim($mailbox));
        if (strlen($mailbox) > self::MAX_ADDRESS_LENGTH || filter_var($mailbox, FILTER_VALIDATE_EMAIL) === false) {
            return ['data' => null, 'error' => 'mailbox must be a valid email address'];
        }

        $count = $input['count'] ?? null;
        if (is_string($count) && preg_match('/^\d{1,6}$/', $count) === 1) {
            $count = (int) $count;
        }
        if (! is_int($count) || $count < 1 || $count > self::MAX_COUNT) {
            return ['data' => null, 'error' => 'count must be an integer from 1 to '.self::MAX_COUNT];
        }

        return ['data' => ['mailbox' => $mailbox, 'count' => $count], 'error' => null];
    }

    public static function topic(string $address): string
    {
        return NotificationTopics::mailKey($address);
    }

    /**
     * No address: the text reaches FCM and the lock screen (NFR-S05). The
     * inbox row's type (`mail.new:<address>`) still tells the app, over the
     * token-protected API, which mailbox it was.
     */
    public static function body(int $count): string
    {
        return $count.' email baru di kotak surat Anda';
    }

    /**
     * No `id`, so the push carries the inbox row id instead of the address.
     *
     * @return array{type: string}
     */
    public static function data(): array
    {
        return ['type' => 'mail'];
    }

    /** Domain part only: the full address is personal data and is never logged. */
    public static function domain(string $address): string
    {
        $at = strrpos($address, '@');

        return $at === false ? '' : substr($address, $at + 1);
    }

    /**
     * Log form of an address when the domain alone is not enough to follow
     * a case: first letter and domain (`b***@ponorogo.go.id`).
     */
    public static function mask(string $address): string
    {
        $at = strrpos($address, '@');
        if ($at === false || $at === 0) {
            return '***';
        }

        return substr($address, 0, 1).'***@'.substr($address, $at + 1);
    }
}
