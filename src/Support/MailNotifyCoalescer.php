<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Decides whether a (sub, mailbox) pair may be notified now. The first
 * notice claims the pair for WINDOW_SECONDS; later ones inside the window
 * are coalesced (dropped), so a busy mailbox does not flood the phone.
 *
 * The store is one atomic "add if absent" call, so two concurrent requests
 * cannot both claim the pair. In production it is Cache::add. The key is a
 * hash: neither the sub nor the address sits in the cache in the clear.
 */
final class MailNotifyCoalescer
{
    /** @param \Closure(string, int): bool $add  stores the key for N seconds only if absent; true when it stored */
    public function __construct(private readonly \Closure $add, private readonly int $windowSeconds = MailNotify::WINDOW_SECONDS) {}

    public static function key(string $sub, string $address): string
    {
        return 'kisara_app:mail_notify:'.hash('sha256', $sub."\n".strtolower($address));
    }

    /** True when this pair has not been notified inside the window (and is now claimed). */
    public function claim(string $sub, string $address): bool
    {
        return ($this->add)(self::key($sub, $address), $this->windowSeconds);
    }
}
