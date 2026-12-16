<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Support\Tte\TteVerifySlots;

/**
 * Global cap on concurrent verifications (TteVerifySlots). Callers acquire
 * BEFORE reading the document and release in `finally`. The lock outlives
 * the Esign Client timeout by a minute, so a worker that dies holding it
 * frees the slot on its own.
 */
class TteVerifyGate
{
    public function acquire(): ?Lock
    {
        $slots = TteVerifySlots::count(config('nawasara-asn-portal.kisara_app.tte.verify_slots'));

        $lock = TteVerifySlots::acquire($slots, function (int $slot) {
            $lock = Cache::lock(TteVerifySlots::key($slot), EsignClient::VERIFY_TIMEOUT + 60);

            return $lock->get() ? $lock : null;
        });

        if ($lock === null) {
            Log::warning('tte.verify busy', ['slots' => $slots]);
        }

        return $lock;
    }
}
