<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\LauncherCatalog;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;

/**
 * GET /api/v1/kisara-app/launcher
 *
 * The same menu as GET /kisara/launcher, for the signed-in ASN: the NIP
 * comes from the token claims (never a query parameter), and audience and
 * Akses Layanan Kisara filtering plus ETag/304 are LauncherCatalog's.
 *
 * Unlike the web menu it adds the `regional` section: the SSO apps of
 * regional agencies that Portal ASN lists (see LauncherCatalog::regionalEntries).
 */
class LauncherController extends Controller
{
    public function __invoke(Request $request, LauncherCatalog $catalog): JsonResponse|Response
    {
        $nip = KisaraAppIdentity::appNip((array) $request->attributes->get('staff_claims', []));

        if ($nip === null) {
            return response()->json([
                'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
            ], 403);
        }

        return LauncherCatalog::respond($request, $catalog->forNip($nip, includeRegional: true));
    }
}
