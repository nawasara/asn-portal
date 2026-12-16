<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Support\Tte\TtePdf;
use Nawasara\AsnPortal\Support\Tte\TteStatusLookup;
use Nawasara\AsnPortal\Support\Tte\TteVerifyPresenter;

/**
 * Cek TTE use cases shared by the app API and the admin page: verify a
 * document, look up one account, look up the caller's own account. Each one
 * logs one summary line (no identity, no document) and adds one statistics
 * row (TteUsage).
 *
 * The document only ever lives in memory for the length of the request.
 */
class TteChecker
{
    public const PASSWORD_REQUIRED = 'password_required';

    public const PASSWORD_INVALID = 'password_invalid';

    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        private readonly EsignClient $client,
        private readonly TteUsage $usage,
    ) {}

    /**
     * @param  string  $pdf  already checked with TtePdf::check()
     * @return array{outcome: 'ok', result: array<string, mixed>, body: array<string, mixed>}|array{outcome: string}
     */
    public function verify(string $pdf, ?string $password, string $source): array
    {
        $started = microtime(true);
        $answer = $this->client->verifyPdf($pdf, $password);

        if ($answer['outcome'] === 'ok') {
            $result = TteVerifyPresenter::present($answer['body'], new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $outcome = ['outcome' => 'ok', 'result' => $result, 'body' => $answer['body']];
            $label = $result['conclusion'];
        } else {
            // BSrE refused a document it could not open. For an encrypted PDF
            // that is the password; otherwise we cannot tell, so: outage.
            $label = match (true) {
                $answer['outcome'] === 'rejected' && TtePdf::looksEncrypted($pdf) => $password === null || $password === '' ? self::PASSWORD_REQUIRED : self::PASSWORD_INVALID,
                default => self::UNAVAILABLE,
            };
            $outcome = ['outcome' => $label];
        }

        $duration = (int) round((microtime(true) - $started) * 1000);
        $this->usage->record(TteUsage::KIND_VERIFY, $source, $label, $duration);
        Log::info('tte.verify completed', [
            'source' => $source,
            'outcome' => $label,
            'signature_count' => $outcome['result']['signature_count'] ?? null,
            'size_kb' => (int) ceil(strlen($pdf) / 1024),
            'with_password' => $password !== null && $password !== '',
            'duration_ms' => $duration,
        ]);

        return $outcome;
    }

    /**
     * One identity, as given (admin page).
     *
     * @param  'nik'|'email'  $kind
     * @return array{outcome: 'ok', status: string, status_code: ?string, message: ?string}|array{outcome: 'unavailable', reason: string}
     */
    public function status(string $kind, string $value, string $source): array
    {
        $started = microtime(true);
        $answer = $this->client->checkStatus($kind, $value);
        $this->finishStatus($answer['outcome'] === 'ok' ? $answer['status'] : self::UNAVAILABLE, $source, $kind, $started);

        return $answer;
    }

    /**
     * The caller's own account (FR-37), identities in TteIdentity::ownCandidates order.
     *
     * @param  list<array{kind: string, value: string}>  $candidates
     * @return array<string, mixed> TteStatusLookup::run()
     */
    public function ownStatus(array $candidates, string $source): array
    {
        $started = microtime(true);
        $result = TteStatusLookup::run($candidates, fn (string $kind, string $value) => $this->client->checkStatus($kind, $value));
        $this->finishStatus($result['outcome'] === 'ok' ? $result['status'] : self::UNAVAILABLE, $source, $result['matched_by'] ?? null, $started, count($candidates));

        return $result;
    }

    private function finishStatus(string $label, string $source, ?string $matchedBy, float $started, int $tried = 1): void
    {
        $duration = (int) round((microtime(true) - $started) * 1000);
        $this->usage->record(TteUsage::KIND_STATUS, $source, $label, $duration);
        Log::info('tte.status completed', ['source' => $source, 'outcome' => $label, 'matched_by' => $matchedBy, 'identities_tried' => $tried, 'duration_ms' => $duration]);
    }
}
