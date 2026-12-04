<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Nawasara\AsnPortal\Services\KisaraApp\AttentionBuilder;

/**
 * GET /api/v1/kisara-app/home
 *
 * What needs the signed-in ASN's attention (FR-06). Everything is scoped to
 * the `sub` on the token, never to input. An empty list is a normal answer.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request, AttentionBuilder $attention): JsonResponse
    {
        $sub = (string) $request->attributes->get('staff_sub', '');

        return response()->json(
            ['data' => ['attention' => $sub === '' ? [] : $attention->forUser($sub)]],
            200,
            ['Cache-Control' => 'private, no-store'],
        );
    }
}
