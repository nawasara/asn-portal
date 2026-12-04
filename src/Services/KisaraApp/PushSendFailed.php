<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

/**
 * One device failed. `reason` is a short code for the batch log (never a
 * message body or token); `deadToken` means the token can never work and its
 * device row should be deleted.
 */
class PushSendFailed extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $deadToken = false)
    {
        parent::__construct($reason);
    }
}
