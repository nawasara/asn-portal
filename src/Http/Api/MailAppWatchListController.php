<?php

namespace Nawasara\AsnPortal\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\AppWatchListSource;
use Nawasara\AsnPortal\Support\AppWatchList;

/**
 * GET /mail-service/app-watch-list: addresses of mailboxes that someone with
 * the Kisara app should be told about, so Kisara Mail polls them even when
 * nobody there uses web push. Same token and scope as /notify. Only
 * addresses and a timestamp leave: no sub, NIP or name. Cached for 60 s, so
 * a watcher that asks more often does not load the database.
 */
class MailAppWatchListController extends Controller
{
    public function __construct(protected AppWatchListSource $source) {}

    public function __invoke(): JsonResponse
    {
        try {
            $body = Cache::remember('asn-portal:mail-app-watch-list', AppWatchList::CACHE_SECONDS, fn () => AppWatchList::response(
                $this->source->mailboxes(),
                now()->toIso8601String(),
            ));
        } catch (\Throwable $e) {
            Log::error('kisara_app.app_watch_list.failed', ['error' => $e::class]);

            return response()->json(['error' => ['code' => 'watch_list_unavailable', 'message' => 'Daftar pantauan belum tersedia.']], 503);
        }

        return response()->json($body);
    }
}
