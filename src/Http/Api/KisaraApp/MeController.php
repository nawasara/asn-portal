<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\ModuleAccess;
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
    public function __construct(private readonly ModuleAccess $modules) {}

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

        $data = KisaraAppIdentity::present($claims, $this->opd($nip)) + [
            'is_pic' => $this->isPic((string) ($claims['sub'] ?? '')),
            'modules' => $this->modules->forNip($nip),
            'min_version_code' => ModuleAccess::versionCode(config('nawasara-asn-portal.kisara_app.min_version_code')),
            'recommended_version_code' => ModuleAccess::versionCode(config('nawasara-asn-portal.kisara_app.recommended_version_code')),
        ];

        return response()->json(['data' => $data]);
    }

    /**
     * PIC of at least one active registry asset (same source as the Akun
     * Kisara server and site lists). Registry is optional for this package,
     * so without it nobody is a PIC.
     */
    private function isPic(string $sub): bool
    {
        $service = \Nawasara\Registry\Services\AssetAssignmentService::class;

        if ($sub === '' || ! class_exists($service)) {
            return false;
        }

        return app($service)->assetsForKeycloakSub($sub)->isNotEmpty();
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
