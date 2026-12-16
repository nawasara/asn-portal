<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\AttentionBuilder;
use Nawasara\AsnPortal\Services\Tte\TteReminderStore;
use Nawasara\AsnPortal\Services\Tte\TteStateStore;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\AsnPortal\Support\Tte\TteHomeState;

/**
 * GET /api/v1/kisara-app/home
 *
 * What needs the signed-in ASN's attention (FR-06). Everything is scoped to
 * the `sub` on the token, never to input. An empty list is a normal answer.
 *
 * `tte` (FR-37): what the server knows about the ASN's own TTE account
 * (TteHomeState::block), or null. Its warning is also an attention item
 * (`tte_warning`). Reading it never calls BSrE; when `refresh_due` is true
 * the app refreshes it in the background with POST /tte/status.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request, AttentionBuilder $attention, TteStateStore $tteStates, TteReminderStore $tteReminders): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $sub = (string) $request->attributes->get('staff_sub', '');
        $tte = $sub === '' || KisaraAppIdentity::isReviewer($claims) ? null : $this->tte($tteStates, $tteReminders, $sub);

        return response()->json(
            ['data' => ['attention' => $sub === '' ? [] : $attention->forUser($sub, $tte), 'tte' => $tte]],
            200,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    /** A failed read drops the block instead of failing /home. */
    private function tte(TteStateStore $states, TteReminderStore $reminders, string $sub): ?array
    {
        try {
            return TteHomeState::block($states->forSub($sub), $reminders->forSub($sub), now('UTC')->toImmutable(), (bool) config('nawasara-asn-portal.kisara_app.tte.record_own_certificate', false));
        } catch (\Throwable $e) {
            Log::warning('kisara_app.home source failed, item skipped', ['source' => 'tte', 'error' => $e::class]);

            return null;
        }
    }
}
