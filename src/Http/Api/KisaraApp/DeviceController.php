<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Models\KisaraApp\Device;
use Nawasara\AsnPortal\Support\KisaraAppDevice;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;

/**
 * Push devices of the signed-in ASN.
 *
 *   POST   /api/v1/kisara-app/devices   { token, platform?, app_version_code?, device_label?, has_screen_lock? }
 *   DELETE /api/v1/kisara-app/devices   { token }
 *
 * Same shape as the citizen app's device endpoint, in a separate table. The
 * account is always the `sub` on the verified token, never from input (the session id likewise comes from the token's `sid`), and
 * the token is never echoed back. Logs carry only the last 8 characters.
 * POST answers 403 `session_revoked` when the token's row was revoked under
 * the same Keycloak session: an access token outliving its session cannot
 * bring the device back.
 */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $sub = (string) ($claims['sub'] ?? '');
        $nip = KisaraAppIdentity::appNip($claims);

        if ($sub === '' || $nip === null) {
            return response()->json([
                'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
            ], 403);
        }

        $request->merge(['device_label' => KisaraAppDevice::cleanLabel($request->input('device_label'))]);

        $screenLockInput = $request->input('has_screen_lock');
        $screenLock = KisaraAppDevice::screenLock($screenLockInput);
        if ($screenLock === null && $screenLockInput !== null && $screenLockInput !== '') {
            return response()->json([
                'error' => ['code' => 'validation_failed', 'message' => 'has_screen_lock harus true atau false.'],
            ], 422);
        }

        $data = $request->validate([
            'token' => ['required', 'string', 'min:'.KisaraAppDevice::TOKEN_MIN, 'max:'.KisaraAppDevice::TOKEN_MAX, 'regex:'.KisaraAppDevice::TOKEN_PATTERN],
            'platform' => ['nullable', 'string', 'in:'.implode(',', KisaraAppDevice::PLATFORMS)],
            'app_version_code' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'device_label' => ['nullable', 'string', 'max:'.KisaraAppDevice::LABEL_MAX],
        ]);

        $result = Device::register(
            $sub,
            $nip,
            $data['token'],
            $data['platform'] ?? 'android',
            isset($data['app_version_code']) ? (int) $data['app_version_code'] : null,
            $data['device_label'] ?? null,
            KisaraAppDevice::cleanSessionId($claims['sid'] ?? null),
            // FR-27: sign-in approval needs a phone that can confirm with fingerprint or screen lock.
            $screenLock,
        );

        $context = [
            'sub' => $sub,
            'outcome' => $result['outcome'],
            'platform' => $result['device']->platform,
            'token_tail' => KisaraAppDevice::mask($data['token']),
        ];

        if ($result['outcome'] === KisaraAppDevice::REVOKED) {
            Log::warning('kisara_app.device.register_rejected', $context);

            return response()->json([
                'error' => ['code' => 'session_revoked', 'message' => 'Sesi ini sudah diakhiri. Silakan masuk kembali.'],
            ], 403);
        }

        if ($result['outcome'] === KisaraAppDevice::MOVED) {
            // The token now belongs to the caller only; the previous account stops receiving on it.
            Log::warning('kisara_app.device.moved', $context);
        } else {
            Log::info('kisara_app.device.registered', $context);
        }

        return response()->json(['data' => [
            'registered_at' => $result['device']->created_at?->toIso8601String(),
        ]], $result['outcome'] === KisaraAppDevice::CREATED ? 201 : 200);
    }

    /**
     * Only the caller's own token is removed. 204 whatever the input or
     * whether anything matched: sign-out must never get stuck on this call.
     */
    public function destroy(Request $request): Response
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $sub = (string) ($claims['sub'] ?? '');
        $token = $request->input('token');

        $removed = 0;
        if ($sub !== '' && is_string($token) && $token !== '' && strlen($token) <= KisaraAppDevice::TOKEN_MAX) {
            $removed = Device::where('sub', $sub)->where('fcm_token', $token)->delete();
        }

        Log::info('kisara_app.device.unregistered', [
            'sub' => $sub,
            'removed' => $removed,
            'token_tail' => KisaraAppDevice::mask(is_string($token) ? $token : null),
        ]);

        return response()->noContent();
    }
}
