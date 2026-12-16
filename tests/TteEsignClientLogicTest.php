<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Nawasara\AsnPortal\Services\Tte\EsignClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * EsignClient against the real BSrE response shapes (tests/fixtures/tte),
 * through Laravel's HTTP fake: no network.
 *
 * The rule that matters most: a broken or unreachable Esign Client is
 * `unavailable`, never "not registered", or an ASN would be told to register
 * an account they already have.
 */
class TteEsignClientLogicTest extends TestCase
{
    private const URL = 'http://esign.test';

    private const NIK = '3502011234560001';

    private const EMAIL = 'pegawai.contoh@ponorogo.go.id';

    private Factory $http;

    private TteMemoryLogger $log;

    protected function setUp(): void
    {
        $this->http = new Factory;
        $this->log = new TteMemoryLogger;
    }

    private function client(?array $credentials = null): EsignClient
    {
        $credentials ??= ['url' => self::URL.'/', 'username' => 'kisara', 'password' => 'secret-pass'];

        return new EsignClient($this->http, fn () => $credentials, $this->log);
    }

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/fixtures/tte/'.$name);
    }

    public function test_status_issue_with_string_status_code(): void
    {
        $this->http->fake([self::URL.'/api/v2/user/check/status' => Factory::response(self::fixture('status-issue.json'), 200, ['Content-Type' => 'application/json'])]);

        $result = $this->client()->checkStatus('email', self::EMAIL);

        $this->assertSame(['outcome' => 'ok', 'status' => 'ISSUE', 'status_code' => '1111', 'message' => 'Status Sertifikat Anda ISSUE'], $result);
    }

    public function test_status_not_registered_with_int_status_code_is_normalized_to_string(): void
    {
        $this->http->fake(['*' => Factory::response(self::fixture('status-not-registered.json'), 200)]);

        $result = $this->client()->checkStatus('nik', self::NIK);

        $this->assertSame('ok', $result['outcome']);
        $this->assertSame('NOT_REGISTERED', $result['status']);
        $this->assertSame('2011', $result['status_code']);
    }

    public function test_status_request_uses_basic_auth_json_body_and_the_right_key(): void
    {
        $this->http->fake(['*' => Factory::response(self::fixture('status-issue.json'), 200)]);

        $this->client()->checkStatus('nik', self::NIK);

        $this->http->assertSent(function (Request $request) {
            return $request->url() === self::URL.'/api/v2/user/check/status'
                && $request->method() === 'POST'
                && $request->header('Authorization')[0] === 'Basic '.base64_encode('kisara:secret-pass')
                && $request->data() === ['nik' => self::NIK];
        });
    }

    public function test_transient_400_text_body_is_unavailable_not_unregistered(): void
    {
        $this->http->fake(['*' => Factory::response(self::fixture('status-transient-400.txt'), 400, ['Content-Type' => 'text/plain'])]);

        $result = $this->client()->checkStatus('email', self::EMAIL);

        $this->assertSame('unavailable', $result['outcome']);
        $this->assertArrayNotHasKey('status', $result);
    }

    public function test_any_other_4xx_on_status_is_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response('{"message":"bad request"}', 400)]);

        $this->assertSame('unavailable', $this->client()->checkStatus('email', self::EMAIL)['outcome']);
    }

    public function test_connection_failure_is_unavailable(): void
    {
        $this->http->fake(['*' => Factory::failedConnection('cURL error 7: Failed to connect to esign.test')]);

        $result = $this->client()->checkStatus('email', self::EMAIL);

        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'transport'], $result);
    }

    public function test_server_error_unauthorized_and_redirect_are_unavailable(): void
    {
        foreach ([500, 502, 401, 403, 302] as $code) {
            $this->http = new Factory;
            $this->http->fake(['*' => Factory::response('', $code, ['Location' => 'http://elsewhere.test/'])]);

            $this->assertSame('unavailable', $this->client()->checkStatus('email', self::EMAIL)['outcome'], "HTTP {$code}");
        }
    }

    public function test_200_without_a_status_field_is_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response('<html>proxy page</html>', 200, ['Content-Type' => 'text/html'])]);

        $this->assertSame('unavailable', $this->client()->checkStatus('email', self::EMAIL)['outcome']);
    }

    public function test_unknown_status_value_is_kept_only_when_it_looks_like_a_code(): void
    {
        $this->http->fake(['*' => Factory::response('{"status":"weird value!","status_code":null,"message":"null"}', 200)]);

        $result = $this->client()->checkStatus('email', self::EMAIL);

        $this->assertSame(['outcome' => 'ok', 'status' => 'UNKNOWN', 'status_code' => null, 'message' => null], $result);
    }

    public function test_missing_credentials_is_unavailable_without_a_request(): void
    {
        $this->http->fake();

        $result = $this->client(['url' => '', 'username' => null, 'password' => null])->checkStatus('email', self::EMAIL);

        $this->assertSame(['outcome' => 'unavailable', 'reason' => 'not_configured'], $result);
        $this->http->assertNothingSent();
    }

    public function test_verify_valid_returns_the_body(): void
    {
        $this->http->fake([self::URL.'/api/v2/verify/pdf' => Factory::response(self::fixture('verify-valid-3-signers.json'), 200)]);

        $result = $this->client()->verifyPdf('%PDF-1.7 fake', null);

        $this->assertSame('ok', $result['outcome']);
        $this->assertSame('VALID', $result['body']['conclusion']);
        $this->assertCount(3, $result['body']['signatureInformations']);
    }

    public function test_verify_sends_base64_and_password_only_when_given(): void
    {
        $this->http->fake(['*' => Factory::response(self::fixture('verify-no-signature.json'), 200)]);

        $this->client()->verifyPdf('%PDF-1.4 abc', null);
        $this->client()->verifyPdf('%PDF-1.4 abc', 'rahasia');

        $sent = $this->http->recorded()->map(fn (array $pair) => $pair[0]->data())->all();
        $this->assertSame(['file' => base64_encode('%PDF-1.4 abc')], $sent[0]);
        $this->assertSame(['file' => base64_encode('%PDF-1.4 abc'), 'password' => 'rahasia'], $sent[1]);
    }

    public function test_verify_4xx_is_rejected_and_transient_text_is_unavailable(): void
    {
        $this->http->fake(['*' => $this->http->sequence()
            ->push('{"message":"Dokumen tidak dapat dibuka"}', 400)
            ->push(self::fixture('status-transient-400.txt'), 400)]);

        $this->assertSame(['outcome' => 'rejected', 'http_status' => 400], $this->client()->verifyPdf('%PDF-1.4', 'salah'));
        $this->assertSame('unavailable', $this->client()->verifyPdf('%PDF-1.4', null)['outcome']);
    }

    public function test_verify_200_without_conclusion_is_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response('{"foo":1}', 200)]);

        $this->assertSame('unavailable', $this->client()->verifyPdf('%PDF-1.4', null)['outcome']);
    }

    public function test_logs_never_carry_identity_document_or_credentials(): void
    {
        $this->http->fake(['*' => $this->http->sequence()
            ->push(self::fixture('status-issue.json'), 200)
            ->push(self::fixture('status-transient-400.txt'), 400)
            ->push(self::fixture('verify-valid-3-signers.json'), 200)
            ->pushFailedConnection()]);

        $client = $this->client();
        $client->checkStatus('nik', self::NIK);
        $client->checkStatus('email', self::EMAIL);
        $client->verifyPdf('%PDF-1.7 SECRETDOC', 'pdf-pass');
        $client->verifyPdf('%PDF-1.7 SECRETDOC', null);

        $all = json_encode($this->log->records);
        $this->assertNotEmpty($this->log->records, 'every call is logged');
        foreach ([self::NIK, self::EMAIL, 'SECRETDOC', base64_encode('%PDF-1.7 SECRETDOC'), 'pdf-pass', 'secret-pass', 'kisara', 'esign.test'] as $needle) {
            $this->assertStringNotContainsString($needle, (string) $all, "log leaks {$needle}");
        }
    }

    public function test_test_connection_reports_success_for_a_not_registered_probe(): void
    {
        $this->http->fake(['*' => Factory::response(self::fixture('status-not-registered.json'), 200)]);

        $result = $this->client()->testConnection();

        $this->assertTrue($result['success']);
        $this->http->assertSent(fn (Request $r) => isset($r->data()['email']) && str_ends_with($r->data()['email'], '.invalid'));
    }

    public function test_test_connection_reports_failure_when_unavailable(): void
    {
        $this->http->fake(['*' => Factory::response('', 401)]);

        $result = $this->client()->testConnection();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('401', $result['message']);
    }
}

/** Collects log records so a test can check what would have been written. */
final class TteMemoryLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}
