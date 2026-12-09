<?php

namespace Nawasara\AsnPortal\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;
use Symfony\Component\HttpFoundation\Response;

/**
 * NFR-S12 for /login-approval/*: runs after api.auth and the scope check,
 * and lets through only Keycloak's dedicated token, one with a non-empty
 * IP allow-list whose only scope is asn-portal.login-approval. A general
 * token that happens to carry the scope too is refused with 403, so a leak
 * of some other token can never create or read sign-in approvals.
 */
class RequireLoginApprovalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get('api_token');

        $allowed = is_object($token)
            && method_exists($token, 'scopeNames')
            && Rules::dedicatedToken(is_array($token->allowed_ips ?? null) ? $token->allowed_ips : null, $token->scopeNames());

        if (! $allowed) {
            Log::warning('login_approval.token_refused', ['token_id' => is_object($token) ? ($token->id ?? null) : null]);

            return response()->json(['error' => ['code' => 'forbidden', 'message' => 'Permintaan ditolak.']], 403);
        }

        return $next($request);
    }
}
