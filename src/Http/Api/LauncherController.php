<?php

namespace Nawasara\AsnPortal\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\LauncherCatalog;

/**
 * GET /api/v1/kisara/launcher?nip=   scope: asn-portal.launcher.read
 *
 * The 9-dot menu for Akun Kisara, Kisara Mail and Kisara Workspace, already
 * filtered for one ASN (FR-03, ADR 0006). Called by those products' servers,
 * never by a browser; they keep a 5-minute cache and the last good copy.
 *
 * An item whose audience is an app key (`workspace`, `mail`) is shown only
 * to whoever Akses Layanan Kisara lets use that app (KisaraAccess), the same
 * rule that app's own door applies, so the menu never offers an app that
 * then refuses the person. Fail closed: any error while asking hides the
 * item. A missing Docs icon is a small annoyance; an icon that leads to
 * "sedang uji coba" for every ASN is a visible bug.
 *
 * The catalog building and ETag/304 logic live in LauncherCatalog, shared
 * with the app endpoint (GET /kisara-app/launcher).
 */
class LauncherController extends Controller
{
    public function index(Request $request, LauncherCatalog $catalog): JsonResponse|Response
    {
        $nip = (string) $request->query('nip', '');

        if (preg_match('/^\d{18}$/', $nip) !== 1) {
            return response()->json([
                'error' => ['code' => 'invalid_nip', 'message' => 'Parameter nip wajib berisi 18 digit NIP.'],
            ], 422);
        }

        return LauncherCatalog::respond($request, $catalog->forNip($nip));
    }
}
