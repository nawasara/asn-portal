<?php

namespace Nawasara\AsnPortal\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppNotifier;
use Nawasara\AsnPortal\Services\KisaraApp\MailboxHolders;
use Nawasara\AsnPortal\Support\MailNotify;
use Nawasara\AsnPortal\Support\MailNotifyCoalescer;

/**
 * POST /mail-service/notify (FSD FR-15): Kisara Mail's server says "N new
 * emails in this mailbox" and every holder with the app gets one notice.
 * Behind the nws_ scope asn-portal.mail.notify, which is separate from
 * holdings: a holdings-only token gets 403.
 *
 * The notice has no subject, no sender and no message id; the app opens the
 * mailbox, not a message. Whether a push goes out is the holder's own switch
 * for that mailbox (topic mail.new:<address>), decided by KisaraAppNotifier.
 */
class MailNotifyController extends Controller
{
    public function __construct(
        protected MailboxHolders $holders,
        protected KisaraAppNotifier $notifier,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $started = microtime(true);

        $checked = MailNotify::validate($request->only(['mailbox', 'count']));
        if ($checked['data'] === null) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => $checked['error']]], 422);
        }

        ['mailbox' => $address, 'count' => $count] = $checked['data'];

        $subs = $this->holders->withDevices($address);
        if ($subs === null) {
            Log::info('kisara_app.mail_notify', ['outcome' => 'unknown_mailbox', 'domain' => MailNotify::domain($address)]);

            return response()->json(['error' => ['code' => 'unknown_mailbox', 'message' => 'Mailbox tidak dikenal.']], 404);
        }

        $coalescer = new MailNotifyCoalescer(function (string $key, int $ttl): bool {
            try {
                return Cache::add($key, 1, $ttl);
            } catch (\Throwable $e) {
                // A broken cache must not silence mail notices: fail open.
                Log::warning('kisara_app.mail_notify.cache_failed', ['error' => $e::class]);

                return true;
            }
        });

        $notified = 0;
        $coalesced = 0;
        foreach ($subs as $sub) {
            if (! $coalescer->claim($sub, $address)) {
                $coalesced++;

                continue;
            }

            $this->notifier->send($sub, MailNotify::topic($address), MailNotify::TITLE, MailNotify::body($address, $count), MailNotify::data($address));
            $notified++;
        }

        Log::info('kisara_app.mail_notify', [
            'outcome' => 'accepted',
            'domain' => MailNotify::domain($address),
            'holders' => count($subs),
            'notified' => $notified,
            'coalesced' => $coalesced,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return response()->json(['data' => ['notified' => $notified]], 202);
    }
}
