<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\KisaraApp\AppSettings;

/**
 * GET /api/v1/kisara-app/public/config (no token, throttled per IP).
 *
 * What the app needs before and without a login: the minimum and
 * recommended version codes (FR-20, database first, then config) and where to ask for help. Nothing
 * personal.
 */
class PublicConfigController extends Controller
{
    public function __construct(private readonly AppSettings $settings) {}

    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => [
            'min_version_code' => $this->settings->minVersionCode(),
            'recommended_version_code' => $this->settings->recommendedVersionCode(),
            'support_url' => $this->settings->supportUrl(),
        ]]);
    }
}
