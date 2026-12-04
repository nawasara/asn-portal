<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\Keycloak\Models\KeycloakUser;

/**
 * GET /api/v1/kisara-app/me
 *
 * Who is this, and may they use the Kisara mobile app? Only an active ASN
 * gets 200; anyone else gets 403 `not_eligible` (never 404, so the app can
 * tell "not allowed" from "no such route"). The app then clears and revokes
 * its token. Identity comes from the verified token only.
 */
class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $nip = KisaraAppIdentity::nip($claims);

        $enabled = $nip !== null ? KeycloakUser::where('username', $nip)->value('enabled') : null;
        $decision = KisaraAppIdentity::eligibility($claims, $enabled === null ? null : (bool) $enabled);

        if (! $decision['eligible']) {
            // No NIP or name in the log line: sub is enough to find the account.
            Log::info('kisara_app.me not_eligible', ['reason' => $decision['reason'], 'sub' => $claims['sub'] ?? null]);

            return response()->json([
                'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
            ], 403);
        }

        return response()->json(['data' => KisaraAppIdentity::present($claims, $this->opd($nip))]);
    }

    /**
     * OPD name from the Registry's SIMAS snapshot. Registry is optional for
     * this package (see ServerController), so without it the OPD is null.
     */
    private function opd(string $nip): ?string
    {
        $snapshot = \Nawasara\Registry\Services\SimasSnapshot::class;

        if (! class_exists($snapshot)) {
            return null;
        }

        $simas = app($snapshot)->forNip($nip);

        return is_array($simas) && is_string($simas['skpd'] ?? null) ? $simas['skpd'] : null;
    }
}
