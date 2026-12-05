<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\KisaraApp\AppSettings;
use Nawasara\AsnPortal\Services\KisaraApp\AttendanceInterest;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;

/**
 * "Kabari saya saat siap" on the attendance teaser (FR-26, D-13).
 *
 *   PUT    /api/v1/kisara-app/teasers/attendance/interest   204, idempotent
 *   DELETE /api/v1/kisara-app/teasers/attendance/interest   204, idempotent
 *
 * The account is the `sub` on the verified token, never from input; there
 * is no body. Both answer 404 while the admin switch `attendance_teaser`
 * is off, so the app sees the feature as absent. The service logs each
 * call with a hash of the sub.
 */
class AttendanceInterestController extends Controller
{
    public function __construct(
        private readonly AppSettings $settings,
        private readonly AttendanceInterest $interest,
    ) {}

    public function store(Request $request): Response|JsonResponse
    {
        return $this->handle($request, fn (string $sub) => $this->interest->record($sub));
    }

    public function destroy(Request $request): Response|JsonResponse
    {
        return $this->handle($request, fn (string $sub) => $this->interest->cancel($sub));
    }

    /** @param  callable(string): bool  $action */
    private function handle(Request $request, callable $action): Response|JsonResponse
    {
        if (! $this->settings->attendanceTeaser()) {
            return response()->json([
                'error' => ['code' => 'not_found', 'message' => 'Fitur ini belum tersedia.'],
            ], 404);
        }

        $claims = (array) $request->attributes->get('staff_claims', []);
        $sub = (string) ($claims['sub'] ?? '');

        if ($sub === '' || KisaraAppIdentity::nip($claims) === null) {
            return response()->json([
                'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
            ], 403);
        }

        $action($sub);

        return response()->noContent(204);
    }
}
