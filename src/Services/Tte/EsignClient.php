<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Closure;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Nawasara\AsnPortal\Support\Tte\TteValues;
use Psr\Log\LoggerInterface;

/**
 * Client of the BSrE Esign Client Service (FR-36..FR-38): a service on the
 * Pemkab internal network (http) with Basic Auth, credentials in Vault group
 * `esign` (url, username, password).
 *
 *   POST {url}/api/v2/verify/pdf          {file: base64, password?}
 *   POST {url}/api/v2/user/check/status   {nik} or {email}
 *
 * Every call has a timeout (verify 90 s: 27 s was measured for 2.9 MB;
 * status 15 s) and follows no redirect. Outcomes:
 *
 *   ok           2xx with the JSON fields we need
 *   rejected     4xx with a JSON body (verify only: the controller explains
 *                it as a password problem when the PDF is encrypted)
 *   unavailable  anything else: no connection, timeout, 5xx, 401/403/408/429,
 *                a redirect, a non-JSON body. The 4xx TEXT body BSrE sends
 *                during outages ("Gagal kirim download dokumen : Internal
 *                Server Error", seen for registered users) is here, so it can
 *                never become "not registered".
 *
 * Logs carry the operation, HTTP status, outcome and duration only: never the
 * NIK, email, document, password, credentials or the service URL.
 */
class EsignClient
{
    public const VAULT_GROUP = 'esign';

    public const VERIFY_TIMEOUT = 90;

    public const STATUS_TIMEOUT = 15;

    public const CONNECT_TIMEOUT = 5;

    /** Address used by testConnection(): reserved TLD, never a real account. */
    public const PROBE_EMAIL = 'connection-test@esign-probe.invalid';

    /**
     * @param  Closure(): array{url?: ?string, username?: ?string, password?: ?string}  $credentials
     */
    public function __construct(
        private readonly Factory $http,
        private readonly Closure $credentials,
        private readonly LoggerInterface $log,
    ) {}

    public function isConfigured(): bool
    {
        return $this->resolvedCredentials() !== null;
    }

    /**
     * @return array{outcome: 'ok', body: array<string, mixed>}|array{outcome: 'rejected', http_status: int}|array{outcome: 'unavailable', reason: string}
     */
    public function verifyPdf(string $pdf, ?string $password): array
    {
        $payload = ['file' => base64_encode($pdf)];
        if ($password !== null && $password !== '') {
            $payload['password'] = $password;
        }

        $result = $this->post('verify', '/api/v2/verify/pdf', $payload, self::VERIFY_TIMEOUT, allowRejected: true);
        if ($result['outcome'] !== 'ok') {
            return $result;
        }
        if (! array_key_exists('conclusion', $result['json'])) {
            $this->log->warning('tte.esign.verify failed', ['reason' => 'bad_body']);

            return ['outcome' => 'unavailable', 'reason' => 'bad_body'];
        }

        return ['outcome' => 'ok', 'body' => $result['json']];
    }

    /**
     * @param  'nik'|'email'  $kind
     * @return array{outcome: 'ok', status: string, status_code: ?string, message: ?string}|array{outcome: 'unavailable', reason: string}
     */
    public function checkStatus(string $kind, string $value): array
    {
        $result = $this->post('status', '/api/v2/user/check/status', [$kind => $value], self::STATUS_TIMEOUT, allowRejected: false);
        if ($result['outcome'] !== 'ok') {
            return $result;
        }
        if (! array_key_exists('status', $result['json'])) {
            $this->log->warning('tte.esign.status failed', ['reason' => 'bad_body']);

            return ['outcome' => 'unavailable', 'reason' => 'bad_body'];
        }

        $json = $result['json'];

        return [
            'outcome' => 'ok',
            'status' => TteValues::code($json['status']),
            'status_code' => TteValues::text($json['status_code'] ?? null, 16),
            'message' => TteValues::text($json['message'] ?? null, 300),
        ];
    }

    /**
     * Vault "test" handler and the admin connectivity indicator: a status
     * check for an address that cannot exist. Any status answer proves the
     * service is reachable and the credentials are accepted.
     *
     * @return array{success: bool, message: string}
     */
    public function testConnection(?string $instance = null): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'message' => 'Credential belum lengkap'];
        }

        $result = $this->checkStatus('email', self::PROBE_EMAIL);

        return $result['outcome'] === 'ok'
            ? ['success' => true, 'message' => 'Esign Client menjawab (status uji: '.$result['status'].')']
            : ['success' => false, 'message' => 'Gagal: '.$result['reason']];
    }

    /**
     * @return array{outcome: 'ok', json: array<string, mixed>}|array{outcome: 'rejected', http_status: int}|array{outcome: 'unavailable', reason: string}
     */
    private function post(string $op, string $path, array $payload, int $timeout, bool $allowRejected): array
    {
        $credentials = $this->resolvedCredentials();
        if ($credentials === null) {
            $this->log->warning("tte.esign.{$op} failed", ['reason' => 'not_configured']);

            return ['outcome' => 'unavailable', 'reason' => 'not_configured'];
        }

        $started = microtime(true);
        try {
            $response = $this->http
                ->withBasicAuth($credentials['username'], $credentials['password'])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout($timeout)
                ->withOptions(['allow_redirects' => false])
                ->post($credentials['url'].$path, $payload);
        } catch (\Throwable $e) {
            // The exception message can carry the internal URL: class only.
            $this->log->warning("tte.esign.{$op} failed", ['reason' => 'transport', 'error' => $e::class, 'duration_ms' => self::since($started)]);

            return ['outcome' => 'unavailable', 'reason' => 'transport'];
        }

        $result = self::classify($response, $allowRejected);
        $context = ['http_status' => $response->status(), 'outcome' => $result['outcome'], 'duration_ms' => self::since($started)];
        if ($result['outcome'] === 'unavailable') {
            $this->log->warning("tte.esign.{$op} failed", $context + ['reason' => $result['reason']]);
        } else {
            $this->log->info("tte.esign.{$op} completed", $context);
        }

        return $result;
    }

    /** @return array{outcome: 'ok', json: array<string, mixed>}|array{outcome: 'rejected', http_status: int}|array{outcome: 'unavailable', reason: string} */
    private static function classify(Response $response, bool $allowRejected): array
    {
        $status = $response->status();
        $json = json_decode($response->body(), true);

        if ($status >= 200 && $status < 300) {
            return is_array($json) ? ['outcome' => 'ok', 'json' => $json] : ['outcome' => 'unavailable', 'reason' => 'bad_body'];
        }

        $clientError = $status >= 400 && $status < 500 && ! in_array($status, [401, 403, 408, 429], true);
        if ($allowRejected && $clientError && is_array($json)) {
            return ['outcome' => 'rejected', 'http_status' => $status];
        }

        return ['outcome' => 'unavailable', 'reason' => 'http_'.$status];
    }

    /** @return array{url: string, username: string, password: string}|null */
    private function resolvedCredentials(): ?array
    {
        try {
            $raw = ($this->credentials)();
        } catch (\Throwable $e) {
            $this->log->error('tte.esign credentials unreadable', ['error' => $e::class]);

            return null;
        }

        $url = is_string($raw['url'] ?? null) ? rtrim(trim($raw['url']), '/') : '';
        $username = is_string($raw['username'] ?? null) ? $raw['username'] : '';
        $password = is_string($raw['password'] ?? null) ? $raw['password'] : '';

        if ($url === '' || $username === '' || $password === '' || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }

        return ['url' => $url, 'username' => $username, 'password' => $password];
    }

    private static function since(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
