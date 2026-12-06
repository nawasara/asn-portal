<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\NotificationPreference;
use Nawasara\AsnPortal\Services\KisaraApp\NotificationTopics;
use Nawasara\AsnPortal\Services\MailboxDirectory;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;

/**
 * Notification switches of the signed-in ASN.
 *
 *   GET   /api/v1/kisara-app/notification-preferences
 *   PATCH /api/v1/kisara-app/notification-preferences   { "vpn.expiring": false }
 *
 * Both answer the full list so the app redraws from the reply. PATCH changes
 * only the keys sent. The list is built by NotificationTopics.
 */
class NotificationPreferenceController extends Controller
{
    public function __construct(private readonly MailboxDirectory $mailboxes) {}

    public function show(Request $request): JsonResponse
    {
        [$sub, $nip] = $this->identity($request);
        if ($sub === '' || $nip === null) {
            return $this->notEligible();
        }

        return $this->respond($sub, $this->addresses($sub, $nip));
    }

    public function update(Request $request): JsonResponse
    {
        [$sub, $nip] = $this->identity($request);
        if ($sub === '' || $nip === null) {
            return $this->notEligible();
        }

        $addresses = $this->addresses($sub, $nip);
        $input = $request->json()->all();

        $error = NotificationTopics::validate($input, $addresses);
        if ($error !== null) {
            return response()->json(['error' => $error], 422);
        }

        if ($input !== []) {
            $now = now();
            $rows = [];
            foreach ($input as $key => $value) {
                $rows[] = ['sub' => $sub, 'key' => (string) $key, 'enabled' => (bool) $value, 'created_at' => $now, 'updated_at' => $now];
            }
            NotificationPreference::upsert($rows, ['sub', 'key'], ['enabled', 'updated_at']);

            Log::info('kisara_app.notification_prefs.updated', ['sub' => $sub, 'changed' => count($rows)]);
        }

        return $this->respond($sub, $addresses);
    }

    private function respond(string $sub, array $addresses): JsonResponse
    {
        $stored = NotificationPreference::where('sub', $sub)->pluck('enabled', 'key')
            ->map(fn ($v) => (bool) $v)->all();

        return response()->json(['data' => [
            'preferences' => NotificationTopics::describe($addresses, $stored),
        ]]);
    }

    /** Addresses of the mailboxes this ASN owns, from the same source as the account portal. */
    private function addresses(string $sub, string $nip): array
    {
        return $this->mailboxes->forUser($sub, $nip)->pluck('address')->all();
    }

    /** @return array{0: string, 1: ?string} */
    private function identity(Request $request): array
    {
        $claims = (array) $request->attributes->get('staff_claims', []);

        return [(string) ($claims['sub'] ?? ''), KisaraAppIdentity::appNip($claims)];
    }

    private function notEligible(): JsonResponse
    {
        return response()->json([
            'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
        ], 403);
    }
}
