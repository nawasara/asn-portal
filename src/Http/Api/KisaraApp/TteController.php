<?php

namespace Nawasara\AsnPortal\Http\Api\KisaraApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Services\MailboxDirectory;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use Nawasara\AsnPortal\Services\Tte\TteChecker;
use Nawasara\AsnPortal\Services\Tte\TteStateStore;
use Nawasara\AsnPortal\Services\Tte\TteUsage;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\AsnPortal\Support\Tte\TteHomeState;
use Nawasara\AsnPortal\Support\Tte\TteIdentity;
use Nawasara\AsnPortal\Support\Tte\TtePdf;
use Nawasara\AsnPortal\Support\Tte\TteValues;
use Nawasara\AsnPortal\Support\Tte\TteVerifyPresenter;

/**
 * Cek TTE for the Kisara app (FR-36, FR-37), through the BSrE Esign Client.
 *
 *   POST /api/v1/kisara-app/tte/verify
 *        multipart/form-data: file (PDF), password? (text)
 *        or a raw body with Content-Type: application/pdf (no password)
 *        200 {data: {conclusion, description, signature_count, signatures: [...],
 *                    own_certificate_recorded: ISO-8601|null}}
 *        413 file_too_large · 422 validation_failed | not_pdf | password_required | password_invalid
 *        503 tte_unavailable
 *   POST /api/v1/kisara-app/tte/status
 *        JSON {nik?: "16 digits"}
 *        200 {data: {status, matched_by: email|nik|null, masked_identity, checked: {emails, nik},
 *                    checked_at, cert_not_after, cert_recorded_at}}
 *        422 validation_failed (nik) · 503 tte_unavailable
 *
 * Only the caller's own account is ever checked (D-22): identities come from
 * the token (Kisara Mail mailbox of the NIP, then the account email) and the
 * NIK the ASN typed. The document stays in memory; the NIK, emails and
 * password are never stored or logged. 10 calls per hour per ASN each (route
 * throttles). Full contract: README "Cek TTE".
 */
class TteController extends Controller
{
    private const UNAVAILABLE_MESSAGE = 'Layanan TTE BSrE sedang tidak dapat dihubungi. Coba lagi nanti.';

    public function __construct(
        private readonly TteChecker $checker,
        private readonly TteStateStore $states,
        private readonly MailboxDirectory $mailboxes,
    ) {}

    public function verify(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        if (KisaraAppIdentity::appNip($claims) === null) {
            return $this->notEligible();
        }
        $sub = (string) ($claims['sub'] ?? '');

        // Verification of a large document was measured at 27 s; the client
        // gives up at 90 s. Keep PHP from stopping first.
        @set_time_limit(EsignClient::VERIFY_TIMEOUT + 30);

        $maxBytes = max(1, (int) config('nawasara-asn-portal.kisara_app.tte.max_upload_mb', 10)) * 1024 * 1024;

        $input = $this->readDocument($request, $maxBytes);
        if (isset($input['error'])) {
            Log::info('kisara_app.tte.verify rejected', ['reason' => $input['error']->getData(true)['error']['code'], 'sub' => $sub]);

            return $input['error'];
        }

        $check = TtePdf::check($input['bytes'], $maxBytes);
        if ($check !== TtePdf::OK) {
            Log::info('kisara_app.tte.verify rejected', ['reason' => $check, 'sub' => $sub]);

            return $check === TtePdf::TOO_LARGE ? $this->tooLarge($maxBytes) : $this->error(422, 'not_pdf', 'Berkas bukan PDF.');
        }

        $outcome = $this->checker->verify($input['bytes'], $input['password'], TteUsage::SOURCE_APP);

        if ($outcome['outcome'] !== 'ok') {
            return match ($outcome['outcome']) {
                TteChecker::PASSWORD_REQUIRED => $this->error(422, 'password_required', 'Dokumen ini bersandi. Masukkan sandinya.'),
                TteChecker::PASSWORD_INVALID => $this->error(422, 'password_invalid', 'Sandi dokumen salah.'),
                default => $this->error(503, 'tte_unavailable', self::UNAVAILABLE_MESSAGE),
            };
        }

        $recorded = KisaraAppIdentity::isReviewer($claims) ? null : $this->recordOwnCertificate($sub, $claims, $outcome['body']);

        return response()->json(
            ['data' => $outcome['result'] + ['own_certificate_recorded' => TteValues::iso($recorded)]],
            200,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    public function status(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $nip = KisaraAppIdentity::appNip($claims);
        if ($nip === null) {
            return $this->notEligible();
        }
        $sub = (string) ($claims['sub'] ?? '');

        $unknown = array_diff(array_keys($request->json()->all()), ['nik']);
        $nik = $request->json('nik');
        if ($unknown !== [] || ($nik !== null && ! TteIdentity::validNik($nik))) {
            Log::info('kisara_app.tte.status rejected', ['field' => $unknown !== [] ? 'unknown' : 'nik', 'sub' => $sub]);

            return response()->json(['error' => [
                'code' => 'validation_failed',
                'message' => $unknown !== [] ? 'Permintaan tidak valid.' : 'NIK harus 16 angka.',
                'details' => ['field' => $unknown !== [] ? 'unknown' : 'nik'],
            ]], 422);
        }

        // The store reviewer is not a Pemkab employee: nothing to look up (D-15).
        if (KisaraAppIdentity::isReviewer($claims)) {
            return $this->statusResponse(['status' => 'NOT_REGISTERED', 'matched_by' => null, 'masked_identity' => null, 'checked' => ['emails' => 0, 'nik' => false]], null, null);
        }

        $candidates = TteIdentity::ownCandidates($this->mailbox($nip), is_string($claims['email'] ?? null) ? $claims['email'] : null, $nik);
        $result = $this->checker->ownStatus($candidates, TteUsage::SOURCE_APP);

        if ($result['outcome'] !== 'ok') {
            return $this->error(503, 'tte_unavailable', self::UNAVAILABLE_MESSAGE);
        }

        $state = null;
        try {
            $this->states->recordStatus($sub, $result['status'], $result['matched_by']);
            $state = $this->states->forSub($sub);
        } catch (\Throwable $e) {
            Log::warning('kisara_app.tte.status state not saved', ['error' => $e::class, 'sub' => $sub]);
        }

        Log::info('kisara_app.tte.status answered', ['status' => $result['status'], 'matched_by' => $result['matched_by'], 'sub' => $sub]);

        return $this->statusResponse($result, $state, now()->toImmutable());
    }

    /** @return array{bytes: string, password: ?string}|array{error: JsonResponse} */
    private function readDocument(Request $request, int $maxBytes): array
    {
        $file = $request->file('file');

        if ($file === null && str_starts_with(strtolower((string) $request->header('Content-Type')), 'application/pdf')) {
            return ['bytes' => (string) $request->getContent(), 'password' => null];
        }

        $extraFields = array_diff(array_keys($request->request->all()), ['password']);
        $extraFiles = array_diff(array_keys($request->files->all()), ['file']);
        if (! $file instanceof UploadedFile || ! $file->isValid() || $extraFields !== [] || $extraFiles !== []) {
            if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                return ['error' => $this->tooLarge($maxBytes)];
            }

            return ['error' => $this->error(422, 'validation_failed', 'Pilih satu berkas PDF.', ['field' => $extraFields !== [] || $extraFiles !== [] ? 'unknown' : 'file'])];
        }

        $password = $request->request->get('password');
        if ($password !== null && (! is_string($password) || strlen($password) > 256)) {
            return ['error' => $this->error(422, 'validation_failed', 'Sandi dokumen tidak valid.', ['field' => 'password'])];
        }

        // Size first: never read a file larger than allowed into memory.
        if ((int) $file->getSize() > $maxBytes) {
            return ['error' => $this->tooLarge($maxBytes)];
        }

        return ['bytes' => (string) file_get_contents($file->getRealPath()), 'password' => $password === '' ? null : $password];
    }

    /**
     * FR-36: a sound signature whose certificate name is the caller's own
     * name records that certificate's end date for this caller only.
     */
    private function recordOwnCertificate(string $sub, array $claims, array $body): ?\DateTimeImmutable
    {
        $name = is_string($claims['name'] ?? null) ? $claims['name'] : '';
        $notAfter = $sub === '' ? null : TteVerifyPresenter::ownCertificateNotAfter($body, $name);
        if ($notAfter === null) {
            return null;
        }

        try {
            $this->states->recordCertificate($sub, $notAfter);
            Log::info('kisara_app.tte own certificate recorded', ['sub' => $sub]);
        } catch (\Throwable $e) {
            Log::warning('kisara_app.tte own certificate not saved', ['error' => $e::class, 'sub' => $sub]);

            return null;
        }

        return $notAfter;
    }

    private function mailbox(string $nip): ?string
    {
        if ($nip === KisaraAppIdentity::REVIEWER_NIP) {
            return null;
        }

        try {
            return $this->mailboxes->personalAddress($nip);
        } catch (\Throwable $e) {
            Log::warning('kisara_app.tte mailbox lookup failed', ['error' => $e::class]);

            return null;
        }
    }

    private function statusResponse(array $result, ?array $state, ?\DateTimeImmutable $checkedAt): JsonResponse
    {
        $block = TteHomeState::block($state, $checkedAt ?? new \DateTimeImmutable);

        return response()->json(['data' => [
            'status' => $result['status'],
            'matched_by' => $result['matched_by'],
            'masked_identity' => $result['masked_identity'],
            'checked' => $result['checked'],
            'checked_at' => TteValues::iso($checkedAt),
            'cert_not_after' => $block['cert_not_after'] ?? null,
            'cert_recorded_at' => $block['cert_recorded_at'] ?? null,
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function tooLarge(int $maxBytes): JsonResponse
    {
        return $this->error(413, 'file_too_large', 'Berkas lebih dari '.intdiv($maxBytes, 1024 * 1024).' MB.');
    }

    private function error(int $status, string $code, string $message, ?array $details = null): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null) {
            $error['details'] = $details;
        }

        return response()->json(['error' => $error], $status);
    }

    private function notEligible(): JsonResponse
    {
        return $this->error(403, 'not_eligible', 'Akun ini tidak dapat memakai aplikasi Kisara.');
    }
}
