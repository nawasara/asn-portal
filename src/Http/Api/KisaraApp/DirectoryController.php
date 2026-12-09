<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\KisaraApp\DirectorySearch;
use Nawasara\AsnPortal\Services\MailboxDirectory;
use Nawasara\AsnPortal\Support\KisaraAppDirectory as Rules;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;

/**
 * ASN directory (FR-28, D-17, NFR-S14).
 *
 *   GET /api/v1/kisara-app/directory?q=&opd=&page=
 *       200 {data:[{id, name, jabatan, opd}], meta:{page, has_more}}, 20 a page
 *       422 q shorter than 3 characters (or 6 digits for a NIP), bad page/opd
 *   GET /api/v1/kisara-app/directory/{id}
 *       200 {data:{name, nip, jabatan, unit, opd, email, email_is_official}} | 404
 *   GET /api/v1/kisara-app/opds
 *       200 {data:[{id, name}]}
 *
 * Only an ASN (NIP token) may read it; anyone else gets 403 not_eligible.
 * The store reviewer gets an empty directory: real names and NIPs are not
 * shown to an account outside the Pemkab (D-15). Directory and detail share
 * a 30-per-minute limit per account (route throttle). There is no export.
 * Logs carry the kind and length of a search, never the term, a NIP or an
 * email.
 */
class DirectoryController extends Controller
{
    public function __construct(
        private readonly DirectorySearch $directory,
        private readonly MailboxDirectory $mailboxes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $started = microtime(true);
        $claims = (array) $request->attributes->get('staff_claims', []);
        if (KisaraAppIdentity::appNip($claims) === null) {
            return $this->notEligible();
        }

        $query = Rules::parseQuery($request->query('q'));
        $page = Rules::parsePage($request->query('page'));
        $opd = Rules::parseOpd($request->query('opd'));

        if ($query['kind'] === Rules::QUERY_INVALID || $page === null || ! $opd['valid']) {
            $field = $query['kind'] === Rules::QUERY_INVALID ? 'q' : ($page === null ? 'page' : 'opd');
            Log::info('kisara_app.directory search rejected', ['field' => $field, 'sub' => $claims['sub'] ?? null]);

            return response()->json(['error' => [
                'code' => 'validation_failed',
                'message' => $field === 'q'
                    ? 'Kata kunci minimal 3 huruf, atau 6 angka untuk NIP.'
                    : 'Permintaan tidak valid.',
                'details' => ['field' => $field],
            ]], 422);
        }

        $result = KisaraAppIdentity::isReviewer($claims)
            ? ['rows' => [], 'has_more' => false]
            : $this->directory->search($query, $opd['code'], $page);

        $key = (string) config('app.key');
        $items = array_map(fn (array $row) => Rules::presentItem($row, $key), $result['rows']);

        Log::info('kisara_app.directory searched', Rules::searchLogContext($query, $opd['code'] !== null, $page, count($items), $result['has_more']) + [
            'sub' => $claims['sub'] ?? null,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return response()->json([
            'data' => $items,
            'meta' => ['page' => $page, 'has_more' => $result['has_more']],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $started = microtime(true);
        $claims = (array) $request->attributes->get('staff_claims', []);
        if (KisaraAppIdentity::appNip($claims) === null) {
            return $this->notEligible();
        }

        $rowId = KisaraAppIdentity::isReviewer($claims) ? null : Rules::decodeId($id, (string) config('app.key'));
        $row = $rowId !== null ? $this->directory->find($rowId) : null;

        Log::info('kisara_app.directory viewed', [
            'found' => $row !== null,
            'sub' => $claims['sub'] ?? null,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        if ($row === null) {
            return response()->json(['error' => ['code' => 'not_found', 'message' => 'ASN tidak ditemukan.']], 404);
        }

        return response()->json(['data' => Rules::presentDetail($row, $this->mailboxes->personalAddress((string) $row['username']))]);
    }

    public function opds(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        if (KisaraAppIdentity::appNip($claims) === null) {
            return $this->notEligible();
        }

        return response()->json(['data' => KisaraAppIdentity::isReviewer($claims) ? [] : $this->directory->opds()]);
    }

    private function notEligible(): JsonResponse
    {
        return response()->json([
            'error' => ['code' => 'not_eligible', 'message' => 'Akun ini tidak dapat memakai aplikasi Kisara.'],
        ], 403);
    }
}
