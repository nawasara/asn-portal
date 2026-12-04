<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\KisaraApp\ModuleAccess;

/**
 * GET /api/v1/kisara-app/public/config (no token, throttled per IP).
 *
 * What the app needs before and without a login: the minimum and
 * recommended version codes (FR-20) and where to ask for help. Nothing
 * personal.
 */
class PublicConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => [
            'min_version_code' => ModuleAccess::versionCode(config('nawasara-asn-portal.kisara_app.min_version_code')),
            'recommended_version_code' => ModuleAccess::versionCode(config('nawasara-asn-portal.kisara_app.recommended_version_code')),
            'support_url' => (string) config('nawasara-asn-portal.kisara_app.support_url', ''),
        ]]);
    }
}
