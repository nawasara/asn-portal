<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\AppSettings;
use Nawasara\AsnPortal\Services\KisaraApp\AttendanceInterest;
use Nawasara\AsnPortal\Services\KisaraApp\KisaraAppRevoker;
use Nawasara\AsnPortal\Services\KisaraApp\LoginApprovals;
use Nawasara\AsnPortal\Services\KisaraApp\ModuleAccess;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\AsnPortal\Support\KisaraAppTeasers;
use Nawasara\Keycloak\Models\KeycloakUser;

/**
 * GET /api/v1/kisara-app/me
 *
 * Who is this, and may they use the Kisara mobile app? Only an active ASN
 * gets 200; anyone else gets 403 `not_eligible` (never 404, so the app can
 * tell "not allowed" from "no such route"). The app then clears and revokes
 * its token, and every push device of the account is revoked here. Identity
 * comes from the verified token only.
 */
class MeController extends Controller
{
    public function __construct(
        private readonly ModuleAccess $modules,
        private readonly AppSettings $settings,
        private readonly KisaraAppRevoker $revoker,
        private readonly AttendanceInterest $interest,
        private readonly LoginApprovals $approvals,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $nip = KisaraAppIdentity::appNip($claims);

        // The snapshot is keyed by username: the NIP for an ASN, the account
        // name for the store reviewer, so a disabled reviewer is refused too.
        $username = $nip !== null && is_string($claims['preferred_username'] ?? null) ? $claims['preferred_username'] : null;
        $enabled = $username !== null ? KeycloakUser::where('username', $username)->value('enabled') : null;
        $decision = KisaraAppIdentity::eligibility($claims, $enabled === null ? null : (bool) $enabled);

        if (! $decision['eligible']) {
            // No NIP or name in the log line: sub is enough to find the account.
            Log::info('kisara_app.me not_eligible', ['reason' => $decision['reason'], 'sub' => $claims['sub'] ?? null]);

            // Its phones must stop showing this account's notices (SR-01).
            // The revoker never throws and logs its own count.
            $sub = (string) ($claims['sub'] ?? '');
            if ($sub !== '' && KisaraAppIdentity::revokesDevices($decision)) {
                $this->revoker->revokeAll($sub);
            }

            return response()->json([
                'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
            ], 403);
        }

        $sub = (string) ($claims['sub'] ?? '');
        $modules = $this->modules->forNip($nip);

        $data = KisaraAppIdentity::present($claims, $this->opd($nip)) + [
            'is_pic' => $this->isPic($sub),
            'modules' => $modules,
            'min_version_code' => $this->settings->minVersionCode(),
            'recommended_version_code' => $this->settings->recommendedVersionCode(),
            // FR-31: whether sign-in approval covers this ASN; never the reviewer.
            'login_approval' => $this->approvals->coversAccount($nip, KisaraAppIdentity::isReviewer($claims)),
            // The reviewer never sees the attendance teaser: its interest would
            // move the count shown to BKPSDM.
            'teasers' => KisaraAppIdentity::isReviewer($claims) ? KisaraAppTeasers::present(null) : $this->teasers($sub, $modules),
        ];

        return response()->json(['data' => $data]);
    }

    /**
     * `teasers` (FR-26): the attendance teaser only while the admin switch is
     * on and the module is closed for this ASN; the interest lookup runs only
     * then. A failed lookup drops the teaser instead of failing /me.
     *
     * @param  list<array{key: string, enabled: bool, stage: ?int}>  $modules
     */
    private function teasers(string $sub, array $modules): \stdClass
    {
        if ($sub === '' || ! KisaraAppTeasers::attendanceVisible($this->settings->attendanceTeaser(), $modules)) {
            return KisaraAppTeasers::present(null);
        }

        try {
            return KisaraAppTeasers::present($this->interest->isInterested($sub));
        } catch (\Throwable $e) {
            Log::warning('kisara_app.me teaser lookup failed', ['error' => $e::class]);

            return KisaraAppTeasers::present(null);
        }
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
