<?php

namespace Nawasara\AsnPortal\Support;

use Nawasara\AsnPortal\Support\KisaraAppLoginApproval as Rules;

/**
 * Pure input and output of sign-in approval (FR-27): what the Keycloak and
 * app endpoints accept, what the app is shown, the notice texts and the
 * admin counts. No framework.
 */
final class KisaraAppLoginApprovalView
{
    public const USER_AGENT_MAX = 512;

    public const SUB_PATTERN = '/^[A-Za-z0-9-]{1,64}$/D';

    /** Keycloak client ids: letters, digits and the usual separators. */
    public const CLIENT_ID_PATTERN = '/^[A-Za-z0-9._:\/-]{1,255}$/D';

    /** Launcher icon keys are slugs ("kisara-mail"); anything else is not sent. */
    public const ICON_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/D';

    public const APPROVAL_TITLE = 'Permintaan masuk';

    public const APPROVAL_BODY = 'Buka Kisara untuk menyetujui atau menolak.';

    /**
     * Body of POST /login-approval/challenges. Unknown fields are ignored
     * (Keycloak may add some later); a long user agent is cut, never refused,
     * because it is only shown as browser and OS families.
     *
     * @param  array<string, mixed>  $input
     * @return array{data: ?array{sub: string, client_id: string, ip: string, user_agent: ?string}, error: ?string}
     */
    public static function createInput(array $input): array
    {
        $sub = $input['sub'] ?? null;
        $client = $input['client_id'] ?? null;
        $ip = $input['ip'] ?? null;
        $ua = $input['user_agent'] ?? null;

        $fail = fn (string $error) => ['data' => null, 'error' => $error];

        if (! is_string($sub) || preg_match(self::SUB_PATTERN, $sub) !== 1) {
            return $fail('sub tidak sah.');
        }
        if (! is_string($client) || preg_match(self::CLIENT_ID_PATTERN, $client) !== 1) {
            return $fail('client_id tidak sah.');
        }
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return $fail('ip tidak sah.');
        }
        if ($ua !== null && ! is_string($ua)) {
            return $fail('user_agent tidak sah.');
        }

        return ['data' => [
            'sub' => $sub,
            'client_id' => $client,
            'ip' => $ip,
            'user_agent' => is_string($ua) && $ua !== '' ? substr($ua, 0, self::USER_AGENT_MAX) : null,
        ], 'error' => null];
    }

    /**
     * Body of POST /kisara-app/login-approvals/{id}. Unknown fields are
     * refused: an app sending a misspelt field would think it was read.
     *
     * @param  array<string, mixed>  $input
     * @return array{data: ?array{answer: string, number: ?int}, error: ?string}
     */
    public static function answerInput(array $input): array
    {
        foreach (array_keys($input) as $key) {
            if ($key !== 'answer' && $key !== 'number') {
                return ['data' => null, 'error' => 'Isian tidak dikenal.'];
            }
        }

        $answer = $input['answer'] ?? null;
        if (! in_array($answer, Rules::ANSWERS, true)) {
            return ['data' => null, 'error' => 'Jawaban harus approve atau not_me.'];
        }

        $raw = $input['number'] ?? null;
        $number = null;
        if (is_int($raw)) {
            $number = $raw;
        } elseif (is_string($raw) && preg_match('/^\d{1,2}$/D', $raw) === 1) {
            $number = (int) $raw;
        } elseif ($raw !== null) {
            return ['data' => null, 'error' => 'Angka tidak sah.'];
        }

        if ($answer === Rules::ANSWER_APPROVE && $number === null) {
            return ['data' => null, 'error' => 'Pilih angka yang tampil di layar masuk.'];
        }

        return ['data' => ['answer' => $answer, 'number' => $answer === Rules::ANSWER_APPROVE ? $number : null], 'error' => null];
    }

    /**
     * Browser and OS families from a user agent, for "Chrome di Windows".
     * Order matters: Edge and Opera also say Chrome, Chrome also says Safari.
     *
     * @return array{browser: ?string, os: ?string}
     */
    public static function parseUserAgent(?string $ua): array
    {
        if ($ua === null || $ua === '') {
            return ['browser' => null, 'os' => null];
        }

        $browser = match (true) {
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser/') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') && str_contains($ua, 'Version/') => 'Safari',
            default => null,
        };

        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') || str_contains($ua, 'iPod') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return ['browser' => $browser, 'os' => $os];
    }

    /**
     * One entry of GET /kisara-app/login-approvals/pending. Never the number
     * itself (the browser shows it) and never the address. `client_icon` is
     * the launcher icon key of the client when the catalog has a usable one.
     *
     * @param  array{id: string, client_id: string, browser: ?string, os: ?string, ip_city: ?string, choices: list<int>, created_at: int, expires_at: int}  $row  times as unix seconds
     * @param  array<string, array{name: ?string, icon: ?string}>  $apps  client id => catalog entry
     * @return array<string, mixed>
     */
    public static function pendingItem(array $row, array $apps): array
    {
        $app = $apps[$row['client_id']] ?? null;
        $name = is_string($app['name'] ?? null) && $app['name'] !== '' ? $app['name'] : $row['client_id'];
        $icon = $app['icon'] ?? null;

        $item = ['id' => $row['id'], 'client_name' => $name];
        if (is_string($icon) && preg_match(self::ICON_PATTERN, $icon) === 1) {
            $item['client_icon'] = $icon;
        }

        return $item + [
            'browser' => $row['browser'],
            'os' => $row['os'],
            'approx_city' => $row['ip_city'],
            'created_at' => gmdate('Y-m-d\TH:i:sP', $row['created_at']),
            'expires_at' => gmdate('Y-m-d\TH:i:sP', $row['expires_at']),
            'choices' => array_map('intval', array_values($row['choices'])),
        ];
    }

    /**
     * Push of a new request: a title on the status bar, no personal data;
     * the app reads the details over the API (NFR-S13).
     *
     * @return array{title: string, body: string, data: array{type: string, id: string}}
     */
    public static function approvalPush(string $id): array
    {
        return ['title' => self::APPROVAL_TITLE, 'body' => self::APPROVAL_BODY, 'data' => ['type' => Rules::PUSH_TYPE, 'id' => $id]];
    }

    /**
     * Security notice after a denial (D-16): advice to change the password
     * in SIMAS Hebat and a link to Perangkat. Nothing else happens on its own.
     *
     * @return array{title: string, body: string, data: array{type: string}}
     */
    public static function deniedNotice(string $reason, string $appName): array
    {
        if ($reason === Rules::WRONG_NUMBER) {
            return [
                'title' => 'Angka tidak cocok',
                'body' => "Permintaan masuk ke {$appName} ditolak karena angka yang dipilih tidak cocok. Bila bukan Anda yang sedang masuk, segera ganti sandi di SIMAS Hebat dan periksa Perangkat.",
                'data' => ['type' => 'devices'],
            ];
        }

        return [
            'title' => 'Permintaan masuk ditolak',
            'body' => "Anda menolak permintaan masuk ke {$appName}. Sandi Anda mungkin sudah diketahui orang lain: segera ganti sandi di SIMAS Hebat, lalu periksa Perangkat.",
            'data' => ['type' => 'devices'],
        ];
    }

    /** @return array{title: string, body: string, data: array{type: string}} */
    public static function pauseNotice(): array
    {
        $count = Rules::PAUSE_DENIALS;
        $window = self::duration(Rules::PAUSE_WINDOW_SECONDS);
        $pause = self::duration(Rules::PAUSE_SECONDS);

        return [
            'title' => 'Persetujuan masuk dijeda',
            'body' => "Ada {$count} permintaan masuk yang ditolak dalam {$window}. Selama {$pause} ke depan, masuk memakai kode OTP. Bila bukan Anda, segera ganti sandi di SIMAS Hebat dan periksa Perangkat.",
            'data' => ['type' => 'devices'],
        ];
    }

    /** Seconds as Indonesian text: whole hours as "N jam", anything else as "N menit". */
    public static function duration(int $seconds): string
    {
        return $seconds % 3600 === 0 ? intdiv($seconds, 3600).' jam' : intdiv($seconds, 60).' menit';
    }

    /**
     * Admin counts of the last 30 days from grouped rows. `stale` is the
     * number of pending rows already past expiry (counted as expired);
     * `pauses` the denials that started a pause.
     *
     * @param  list<array{status: string, reason: ?string, total: int|string, pauses: int|string|null, stale: int|string|null}>  $rows
     * @return array{total: int, approved: int, denied: int, denied_not_me: int, denied_wrong_number: int, expired: int, cancelled: int, pending: int, paused: int}
     */
    public static function stats(array $rows): array
    {
        $out = ['total' => 0, 'approved' => 0, 'denied' => 0, 'denied_not_me' => 0, 'denied_wrong_number' => 0, 'expired' => 0, 'cancelled' => 0, 'pending' => 0, 'paused' => 0];

        foreach ($rows as $row) {
            $total = (int) $row['total'];
            $stale = min($total, (int) ($row['stale'] ?? 0));
            $out['total'] += $total;
            $out['paused'] += (int) ($row['pauses'] ?? 0);

            switch ($row['status']) {
                case Rules::APPROVED:
                    $out['approved'] += $total;
                    break;
                case Rules::EXPIRED:
                    $out['expired'] += $total;
                    break;
                case Rules::CANCELLED:
                    $out['cancelled'] += $total;
                    break;
                case Rules::PENDING:
                    $out['expired'] += $stale;
                    $out['pending'] += $total - $stale;
                    break;
                case Rules::DENIED:
                    $out['denied'] += $total;
                    $out[$row['reason'] === Rules::WRONG_NUMBER ? 'denied_wrong_number' : 'denied_not_me'] += $total;
                    break;
            }
        }

        return $out;
    }
}
