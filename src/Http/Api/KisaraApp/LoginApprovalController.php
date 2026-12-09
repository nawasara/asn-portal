<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Nawasara\AsnPortal\Http\Api\LoginApprovalChallengeController;
use Nawasara\AsnPortal\Services\KisaraApp\LoginApprovals;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Nawasara\AsnPortal\Support\KisaraAppLoginApprovalView as View;

/**
 * Sign-in approval, app side (FR-27).
 *
 *   GET  /api/v1/kisara-app/login-approvals/pending
 *        {data:[{id, client_name, client_icon?, browser, os, approx_city, created_at, expires_at, choices}]}
 *   POST /api/v1/kisara-app/login-approvals/{id}  {answer: approve|not_me, number}
 *        200 {data:{status}} | 404 not the caller's | 409 finished | 422 wrong_number (now denied)
 *
 * The account is always the `sub` of the verified token; a request of
 * another account is unknown (404). The fingerprint/screen-lock check
 * happens in the app before it calls approve (NFR-S13).
 */
class LoginApprovalController extends Controller
{
    public function __construct(private readonly LoginApprovals $approvals) {}

    public function pending(Request $request): JsonResponse
    {
        $sub = (string) $request->attributes->get('staff_sub', '');

        return response()->json(['data' => $sub === '' ? [] : $this->approvals->pendingFor($sub)]);
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $sub = (string) $request->attributes->get('staff_sub', '');
        if ($sub === '' || preg_match(LoginApprovalChallengeController::ID_PATTERN, $id) !== 1) {
            return $this->error('not_found', 'Permintaan tidak ditemukan.', 404);
        }

        $checked = View::answerInput($request->isJson() ? $request->json()->all() : $request->request->all());
        if ($checked['data'] === null) {
            return $this->error('validation_failed', (string) $checked['error'], 422);
        }

        $result = $this->approvals->answer($sub, strtolower($id), $checked['data']['answer'], $checked['data']['number'], (string) Str::uuid());

        return match (true) {
            $result['result'] === 'not_found' => $this->error('not_found', 'Permintaan tidak ditemukan.', 404),
            $result['result'] === 'finished' => response()->json(['error' => [
                'code' => 'already_finished',
                'message' => 'Permintaan ini sudah selesai.',
                'details' => ['status' => $result['status']],
            ]], 409),
            $result['reason'] === Rules::WRONG_NUMBER => response()->json(['error' => [
                'code' => Rules::WRONG_NUMBER,
                'message' => 'Angka tidak cocok. Permintaan ditolak.',
                'details' => ['status' => Rules::DENIED],
            ]], 422),
            default => response()->json(['data' => ['status' => $result['status']]]),
        };
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
