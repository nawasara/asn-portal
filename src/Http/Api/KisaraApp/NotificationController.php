<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Notification;
use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppNotifier;
use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;
use Nawasara\AsnPortal\Support\KisaraAppSecurityAck;

/**
 * The signed-in ASN's inbox. Same shape as the citizen inbox.
 *
 *   GET   /api/v1/kisara-app/notifications?page=1
 *   PATCH /api/v1/kisara-app/notifications/{id}/read
 *   PATCH /api/v1/kisara-app/notifications/read-all
 *   POST  /api/v1/kisara-app/notifications/{id}/ack   {answer: mine|not_mine}, security notices only
 *   POST  /api/v1/kisara-app/notifications/test   (one push to the caller's own phones)
 *
 * The inbox fills whatever the push switches say. Every query is scoped to
 * the `sub` on the token, never to input.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sub = $this->sub($request);

        $page = Notification::query()
            ->inboxOf($sub)
            ->latest('created_at')
            ->latest('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Notification $n) => $this->present($n))->all(),
            'meta' => [
                // Whole inbox, not this page: the tab badge reads it.
                'unread' => Notification::query()->inboxOf($sub)->whereNull('read_at')->count(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'retention_days' => Notification::retentionDays(),
            ],
        ]);
    }

    /**
     * Idempotent: an already-read entry keeps its first read_at. 404 for an
     * id that is not the caller's, same as one that does not exist.
     */
    public function markRead(Request $request, string $id): JsonResponse
    {
        $notification = Notification::query()->inboxOf($this->sub($request))->find($id);

        if (! $notification) {
            return response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Kabar tidak ditemukan.'],
            ], 404);
        }

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['data' => $this->present($notification)]);
    }

    /**
     * The ASN's answer to a security notice ("Ini saya" / "Bukan saya").
     * A later answer replaces the earlier one (a person may change their
     * mind after checking); acking also marks the entry read. 404 for an id
     * that is not the caller's, 422 `not_security` for other types.
     */
    public function ack(Request $request, string $id): JsonResponse
    {
        $sub = $this->sub($request);

        // Body is checked before the lookup, so a bad body gets 422 even for an unknown id.
        if (($error = KisaraAppSecurityAck::validate($request->json()->all())) !== null) {
            Log::info('kisara_app.notification.ack_rejected', ['sub' => $sub, 'code' => $error['code']]);

            return response()->json(['error' => $error], 422);
        }

        $notification = Notification::query()->inboxOf($sub)->find($id);

        if (! $notification) {
            Log::info('kisara_app.notification.ack_rejected', ['sub' => $sub, 'code' => 'not_found']);

            return response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Kabar tidak ditemukan.'],
            ], 404);
        }

        if (! KisaraAppSecurityAck::ackable($notification->type)) {
            Log::info('kisara_app.notification.ack_rejected', ['sub' => $sub, 'code' => 'not_security']);

            return response()->json([
                'error' => ['code' => 'not_security', 'message' => 'Hanya kabar keamanan yang dapat dijawab.'],
            ], 422);
        }

        $previous = $notification->ack_answer;
        $answer = (string) $request->json('answer');

        $notification->forceFill([
            'acked_at' => now(),
            'ack_answer' => $answer,
            'read_at' => $notification->read_at ?? now(),
        ])->save();

        Log::info('kisara_app.notification.acked', [
            'sub' => $sub,
            'notification_id' => $notification->id,
            'type' => $notification->type,
            'answer' => $answer,
            'previous_answer' => $previous,
        ]);

        return response()->json(['data' => $this->present($notification)]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $sub = $this->sub($request);

        $updated = Notification::query()->inboxOf($sub)->whereNull('read_at')->update(['read_at' => now()]);

        Log::info('kisara_app.notifications.read_all', ['sub' => $sub, 'updated' => $updated]);

        return response()->json(['data' => ['updated' => $updated, 'unread' => 0]]);
    }

    /**
     * Proves push works end to end for the caller. Goes only to the caller's
     * own devices, and the route is limited to 3 per hour per account
     * (limiter `nawasara-kisara-app-test-notification`). 202: the push is on
     * its way, delivery is up to FCM and the phone.
     */
    public function test(Request $request, KisaraAppNotifier $notifier): JsonResponse
    {
        $sub = $this->sub($request);

        $row = $notifier->send(
            $sub,
            NotificationTopics::TEST,
            'Kabar uji Kisara',
            'Pemberitahuan di HP Anda berjalan dengan baik.',
        );

        Log::info('kisara_app.notifications.test', ['sub' => $sub]);

        return response()->json(['data' => ['id' => $row?->id]], 202);
    }

    /** Allow-list, not toArray(): a column added later does not leak by default. */
    private function present(Notification $n): array
    {
        return [
            'id' => $n->id,
            'type' => $n->type,
            'title' => $n->title,
            'body' => $n->body,
            'data' => $n->data ?? (object) [],
            'read_at' => $n->read_at?->toIso8601String(),
            'acked_at' => $n->acked_at?->toIso8601String(),
            'ack_answer' => $n->ack_answer,
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }

    private function sub(Request $request): string
    {
        return (string) (((array) $request->attributes->get('staff_claims', []))['sub'] ?? '');
    }
}
