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
use Nawasara\AsnPortal\Services\Tte\TteReminderStore;
use Nawasara\AsnPortal\Services\Tte\TteStateStore;
use Nawasara\AsnPortal\Services\Tte\TteUsage;
use Nawasara\AsnPortal\Services\Tte\TteVerifyGate;
use Nawasara\AsnPortal\Support\KisaraAppIdentity;
use Nawasara\AsnPortal\Support\Tte\TteHomeState;
use Nawasara\AsnPortal\Support\Tte\TteIdentity;
use Nawasara\AsnPortal\Support\Tte\TtePdf;
use Nawasara\AsnPortal\Support\Tte\TteProfile;
use Nawasara\AsnPortal\Support\Tte\TteReminderSchedule;
use Nawasara\AsnPortal\Support\Tte\TteStatusLookup;
use Nawasara\AsnPortal\Support\Tte\TteValues;
use Nawasara\AsnPortal\Support\Tte\TteVerifyPresenter;

/**
 * Cek TTE for the Kisara app (FR-36, FR-37), through the BSrE Esign Client.
 *
 *   POST /api/v1/kisara-app/tte/verify
 *        multipart/form-data: file (PDF), password? (text)
 *        or a raw body with Content-Type: application/pdf (no password)
 *        200 {data: {conclusion, description, signature_count, signatures: [...],
 *                    own_certificate_recorded: ISO-8601|null (always null while D-25 keeps it off)}}
 *        411 length_required (raw body without Content-Length) · 413 file_too_large
 *        422 validation_failed | not_pdf | password_required | password_invalid
 *        503 tte_busy (all verification slots taken) | tte_unavailable
 *   POST /api/v1/kisara-app/tte/status
 *        no fields (any field: 422 validation_failed, details.field "unknown")
 *        200 {data: {status, matched_by: email|null, masked_identity, checked: {emails},
 *                    checked_at, cert_not_after, cert_recorded_at}}
 *            status NO_OFFICIAL_EMAIL: no @ponorogo.go.id address, BSrE not called
 *        503 tte_unavailable
 *
 * Only the caller's own account is ever checked (D-22), and only with
 * official addresses (D-26): the personal Kisara Mail mailboxes of the NIP
 * (the one named after the ASN first), then the account email from the
 * token (only when email_verified is true), each when it ends in
 * @ponorogo.go.id; BSrE is asked at most three times. A failed mailbox
 * lookup never ends as NOT_REGISTERED or NO_OFFICIAL_EMAIL (503 instead). No
 * NIK and no private address ever goes to BSrE from the app. The document
 * stays in memory; emails and password are never stored or logged. The
 * ASN's own certificate dates are recorded and shown only while
 * kisara_app.tte.record_own_certificate is on (D-25, off by default).
 * 10 calls per hour per ASN each (route throttles). Full contract: README
 * "Cek TTE".
 */
class TteController extends Controller
{
    private const UNAVAILABLE_MESSAGE = 'Layanan TTE BSrE sedang tidak dapat dihubungi. Coba lagi nanti.';

    public function __construct(
        private readonly TteChecker $checker,
        private readonly TteStateStore $states,
        private readonly MailboxDirectory $mailboxes,
        private readonly TteVerifyGate $gate,
        private readonly TteReminderStore $reminders,
        private readonly EsignClient $esign,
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

        // Take a slot before the document is read or sent anywhere (review B2).
        $slot = $this->gate->acquire();
        if ($slot === null) {
            Log::info('kisara_app.tte.verify rejected', ['reason' => 'busy', 'sub' => $sub]);

            return $this->error(503, 'tte_busy', 'Pemeriksaan sedang penuh, coba lagi sebentar lagi.');
        }

        try {
            return $this->verifyWithSlot($request, $claims, $sub);
        } finally {
            $slot->release();
        }
    }

    private function verifyWithSlot(Request $request, array $claims, string $sub): JsonResponse
    {
        $maxBytes = self::maxBytes();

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

        $recorded = KisaraAppIdentity::isReviewer($claims) || ! self::recordsOwnCertificate()
            ? null
            : $this->recordOwnCertificate($sub, $claims, $outcome['body']);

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

        // D-26: the request carries nothing; a NIK (or anything else) is refused.
        if (array_keys($request->json()->all() + $request->request->all()) !== []) {
            Log::info('kisara_app.tte.status rejected', ['field' => 'unknown', 'sub' => $sub]);

            return $this->error(422, 'validation_failed', 'Permintaan tidak valid.', ['field' => 'unknown']);
        }

        $noOfficialEmail = ['status' => TteStatusLookup::NO_OFFICIAL_EMAIL, 'matched_by' => null, 'masked_identity' => null, 'checked' => ['emails' => 0]];

        // The store reviewer is not a Pemkab employee: nothing to look up (D-15).
        if (KisaraAppIdentity::isReviewer($claims)) {
            return $this->statusResponse($noOfficialEmail, null, null);
        }

        $mailbox = $this->mailboxes($nip);
        $name = is_string($claims['name'] ?? null) ? $claims['name'] : null;
        $candidates = TteIdentity::ownCandidates($mailbox['emails'], TteIdentity::verifiedClaimEmail($claims), $name);
        $result = $this->checker->ownStatus($candidates, TteUsage::SOURCE_APP);

        if ($result['outcome'] !== 'ok' || TteStatusLookup::incomplete($result, $mailbox['failed'])) {
            Log::info('kisara_app.tte.status unavailable', ['mailbox_lookup_failed' => $mailbox['failed'], 'sub' => $sub]);

            return $this->error(503, 'tte_unavailable', self::UNAVAILABLE_MESSAGE);
        }

        // NO_OFFICIAL_EMAIL is not an answer from BSrE: nothing to remember.
        $checkedAt = $result['status'] === TteStatusLookup::NO_OFFICIAL_EMAIL ? null : now('UTC')->toImmutable();
        $state = null;
        $reminder = null;
        try {
            if ($checkedAt !== null) {
                $this->states->recordStatus($sub, $result['status'], $result['matched_by']);
            }
            $state = $this->states->forSub($sub);
            $reminder = $this->reminders->forSub($sub);
        } catch (\Throwable $e) {
            Log::warning('kisara_app.tte.status state not saved', ['error' => $e::class, 'sub' => $sub]);
        }

        Log::info('kisara_app.tte.status answered', ['status' => $result['status'], 'matched_by' => $result['matched_by'], 'sub' => $sub]);

        return $this->statusResponse($result, $state, $checkedAt, $reminder);
    }

    /**
     * POST /tte/reminder {nik} (FR-37b, D-27): turn on the expiry reminder.
     * The NIK is accepted only when BSrE's profile for it carries the
     * caller's own NIP; otherwise 422 nik_mismatch without any profile data.
     * Stored encrypted; never logged or returned (masked ••••••••••••1234).
     */
    public function storeReminder(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        $nip = KisaraAppIdentity::nip($claims);
        if ($nip === null) {
            // Not an ASN, or the store reviewer: nothing to remind about.
            return $this->notEligible();
        }
        $sub = (string) ($claims['sub'] ?? '');

        $body = $request->json()->all() + $request->request->all();
        $unknown = array_diff(array_keys($body), ['nik']);
        $nik = $body['nik'] ?? null;
        if ($unknown !== [] || ! TteIdentity::validNik($nik)) {
            $field = $unknown !== [] ? 'unknown' : 'nik';
            Log::info('kisara_app.tte.reminder rejected', ['reason' => 'validation', 'field' => $field, 'sub' => $sub]);

            return $this->error(422, 'validation_failed', $field === 'nik' ? 'NIK harus 16 angka.' : 'Permintaan tidak valid.', ['field' => $field]);
        }

        $answer = $this->esign->profile($nik);
        if ($answer['outcome'] === 'unavailable') {
            return $this->error(503, 'tte_unavailable', self::UNAVAILABLE_MESSAGE);
        }
        if ($answer['outcome'] !== 'ok' || ! TteProfile::belongsTo($answer['profile'], $nip)) {
            Log::info('kisara_app.tte.reminder rejected', ['reason' => 'nik_mismatch', 'sub' => $sub]);

            return $this->error(422, 'nik_mismatch', 'NIK ini tidak cocok dengan akun Anda.');
        }

        $validUntil = $answer['profile']['valid_until'];
        $this->reminders->save($sub, $nik, $validUntil);
        Log::info('kisara_app.tte.reminder saved', ['sub' => $sub, 'has_date' => $validUntil !== null]);

        return response()->json(['data' => [
            'cert_not_after' => $validUntil,
            'masked_nik' => TteReminderSchedule::maskedNik(substr($nik, -4)),
            'reminder' => true,
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** DELETE /tte/reminder: NIK and date removed at once. 204 always. */
    public function destroyReminder(Request $request): JsonResponse
    {
        $claims = (array) $request->attributes->get('staff_claims', []);
        if (KisaraAppIdentity::nip($claims) === null) {
            return $this->notEligible();
        }
        $sub = (string) ($claims['sub'] ?? '');

        $removed = $sub !== '' && $this->reminders->delete($sub);
        Log::info('kisara_app.tte.reminder deleted', ['sub' => $sub, 'existed' => $removed]);

        return response()->json(null, 204);
    }

    /** @return array{bytes: string, password: ?string}|array{error: JsonResponse} */
    private function readDocument(Request $request, int $maxBytes): array
    {
        $file = $request->file('file');

        if ($file === null && str_starts_with(strtolower((string) $request->header('Content-Type')), 'application/pdf')) {
            // Length first: never read a body larger than allowed (review S5).
            $length = TtePdf::rawLength($request->header('Content-Length'), $maxBytes);
            if ($length === TtePdf::LENGTH_REQUIRED) {
                return ['error' => $this->error(411, 'length_required', 'Kirim berkas dengan Content-Length.')];
            }
            if ($length === TtePdf::TOO_LARGE) {
                return ['error' => $this->tooLarge($maxBytes)];
            }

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

        $password = TtePdf::password($request->request->all()['password'] ?? null);
        if (! $password['valid']) {
            return ['error' => $this->error(422, 'validation_failed', 'Sandi dokumen tidak valid.', ['field' => 'password'])];
        }

        // Size first: never read a file larger than allowed into memory.
        if ((int) $file->getSize() > $maxBytes) {
            return ['error' => $this->tooLarge($maxBytes)];
        }

        return ['bytes' => (string) file_get_contents($file->getRealPath()), 'password' => $password['value']];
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

    /**
     * The ASN's personal Kisara Mail addresses. `failed` marks a lookup
     * error, so a missing address from a broken source is never read as
     * "has none".
     *
     * @return array{emails: list<string>, failed: bool}
     */
    private function mailboxes(string $nip): array
    {
        if ($nip === KisaraAppIdentity::REVIEWER_NIP) {
            return ['emails' => [], 'failed' => false];
        }

        try {
            return ['emails' => $this->mailboxes->personalAddresses($nip), 'failed' => false];
        } catch (\Throwable $e) {
            Log::warning('kisara_app.tte mailbox lookup failed', ['error' => $e::class]);

            return ['emails' => [], 'failed' => true];
        }
    }

    /** Largest PDF accepted, from kisara_app.tte.max_upload_mb (also used by the admin page). */
    public static function maxBytes(): int
    {
        return max(1, (int) config('nawasara-asn-portal.kisara_app.tte.max_upload_mb', 10)) * 1024 * 1024;
    }

    private function statusResponse(array $result, ?array $state, ?\DateTimeImmutable $checkedAt, ?array $reminder = null): JsonResponse
    {
        $block = TteHomeState::block($state, $reminder, $checkedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')), self::recordsOwnCertificate());

        return response()->json(['data' => [
            'status' => $result['status'],
            'matched_by' => $result['matched_by'],
            'masked_identity' => $result['masked_identity'],
            'checked' => $result['checked'],
            'checked_at' => TteValues::iso($checkedAt),
            'cert_not_after' => $block['cert_not_after'] ?? null,
            'cert_recorded_at' => $block['cert_recorded_at'] ?? null,
            'days_left' => $block['days_left'] ?? null,
            'reminder' => $reminder !== null,
            'masked_nik' => $reminder !== null ? TteReminderSchedule::maskedNik($reminder['nik_last4']) : null,
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    /** D-25: own certificate dates are recorded and shown only when switched on. */
    private static function recordsOwnCertificate(): bool
    {
        return (bool) config('nawasara-asn-portal.kisara_app.tte.record_own_certificate', false);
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
