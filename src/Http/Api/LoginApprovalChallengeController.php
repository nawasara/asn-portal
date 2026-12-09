<?php

namespace Nawasara\AsnPortal\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Nawasara\AsnPortal\Services\KisaraApp\LoginApprovals;
use Nawasara\AsnPortal\Support\KisaraAppLoginApprovalView as View;

/**
 * Sign-in approval, Keycloak side (FR-27, NFR-S12). Server to server only:
 * the route group needs an nws_ token with scope asn-portal.login-approval
 * (IP allow-listed on the token). A user token never reaches here, and the
 * `sub` comes from Keycloak, never from a browser.
 *
 *   POST   /api/v1/login-approval/challenges       {sub, client_id, ip, user_agent}
 *          201 {id, number} | 204 not offered (OTP) | 429 {error:{code: paused|resend_limit}} + Retry-After
 *   GET    /api/v1/login-approval/challenges/{id}  200 {status: pending|approved|denied|expired} | 404
 *   DELETE /api/v1/login-approval/challenges/{id}  204 | 404
 *
 * `approved` is answered once; afterwards the request reads as 404.
 */
class LoginApprovalChallengeController extends Controller
{
    public const ID_PATTERN = '/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/D';

    public function __construct(private readonly LoginApprovals $approvals) {}

    public function store(Request $request): JsonResponse|Response
    {
        $started = microtime(true);
        $requestId = $this->requestId($request);

        $checked = View::createInput($request->only(['sub', 'client_id', 'ip', 'user_agent']));
        if ($checked['data'] === null) {
            Log::info('login_approval.rejected', ['request_id' => $requestId, 'reason' => 'validation_failed']);

            return response()->json(['error' => ['code' => 'validation_failed', 'message' => $checked['error']]], 422);
        }

        $result = $this->approvals->create($checked['data'], $requestId);
        $ms = (int) round((microtime(true) - $started) * 1000);

        if ($result['outcome'] === 'throttled') {
            $message = $result['reason'] === 'paused'
                ? 'Persetujuan lewat aplikasi dijeda sementara untuk akun ini.'
                : 'Terlalu banyak permintaan persetujuan. Coba lagi nanti.';

            return response()->json(['error' => ['code' => $result['reason'], 'message' => $message]], 429)
                ->header('Retry-After', (string) max(1, (int) $result['retry_after']))
                ->header('X-Request-Id', $requestId);
        }

        if ($result['outcome'] !== 'offer') {
            return response()->noContent()->header('X-Request-Id', $requestId);
        }

        Log::info('login_approval.create.completed', ['request_id' => $requestId, 'approval_id' => $result['id'], 'duration_ms' => $ms]);

        return response()->json(['id' => $result['id'], 'number' => $result['number']], 201)->header('X-Request-Id', $requestId);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $requestId = $this->requestId($request);
        $status = preg_match(self::ID_PATTERN, $id) === 1 ? $this->approvals->statusForKeycloak(strtolower($id), $requestId) : null;

        if ($status === null) {
            return $this->notFound($requestId);
        }

        return response()->json(['status' => $status])->header('X-Request-Id', $requestId);
    }

    public function destroy(Request $request, string $id): JsonResponse|Response
    {
        $requestId = $this->requestId($request);
        if (preg_match(self::ID_PATTERN, $id) !== 1 || ! $this->approvals->cancel(strtolower($id), $requestId)) {
            return $this->notFound($requestId);
        }

        return response()->noContent()->header('X-Request-Id', $requestId);
    }

    private function notFound(string $requestId): JsonResponse
    {
        return response()->json(['error' => ['code' => 'not_found', 'message' => 'Permintaan tidak ditemukan atau sudah selesai.']], 404)
            ->header('X-Request-Id', $requestId);
    }

    /** Keycloak's X-Request-Id when it is a plain token, else a fresh one. */
    private function requestId(Request $request): string
    {
        $given = $request->header('X-Request-Id');

        return is_string($given) && preg_match('/^[A-Za-z0-9._-]{8,64}$/D', $given) === 1 ? $given : (string) Str::uuid();
    }
}
