<?php
/*
 * Uji persetujuan masuk lewat aplikasi Kisara (FR-27): endpoint Keycloak
 * /api/v1/login-approval/* lewat HTTP kernel sungguhan (api.auth, scope,
 * RequireLoginApprovalToken, throttle) dan endpoint aplikasi lewat
 * controller-nya (identitas `sub` diisi langsung; JWT pegawai tidak diuji di
 * sini). SQLite di memori, cache array, lewat remote-test:
 *
 *   remote-test.sh -- 'composer install -n && php artisan package:discover \
 *     && php packages/nawasara-asn-portal/tests/manual/uji-persetujuan-masuk.php'
 */

$root = dirname(__DIR__, 4);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$app['config']->set('database.default', 'uji');
$app['config']->set('database.connections.uji', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
$app['db']->setDefaultConnection('uji');
$app['config']->set('cache.default', 'array');
$app['config']->set('nawasara-asn-portal.kisara_app.login_approval.min_version_code', 10);
// Tanpa panggilan keluar: alamat uji ada di jaringan privat (dinamai lokal).
$app['config']->set('nawasara-asn-portal.location.enabled', false);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Nawasara\Api\Services\TokenManager;
use Nawasara\AsnPortal\Http\Api\KisaraApp\LoginApprovalController;
use Nawasara\AsnPortal\Models\KisaraApp\LoginApproval;

$gagal = 0;
$cek = function (string $label, bool $ok, string $detail = '') use (&$gagal) {
    if (! $ok) { $gagal++; }
    echo ($ok ? '  OK   ' : '  GAGAL')." {$label}".($detail ? "\n         {$detail}" : '')."\n";
};

// ---- skema ----
Schema::create('users', function ($t) {
    $t->id(); $t->string('name'); $t->string('email')->nullable(); $t->string('password')->nullable(); $t->timestamps();
});
foreach (glob($root.'/packages/nawasara-api/database/migrations/*.php') as $f) { (require $f)->up(); }
foreach ([
    '2026_10_29_100001_create_nawasara_asn_portal_apps_table.php',
    '2026_11_17_100001_add_launcher_columns_to_nawasara_asn_portal_apps.php',
    '2026_12_04_100001_create_nawasara_kisara_app_devices_table.php',
    '2026_12_04_100002_create_nawasara_kisara_app_notifications_tables.php',
    '2026_12_04_100004_add_ack_columns_to_nawasara_kisara_app_notifications.php',
    '2026_12_04_100005_create_nawasara_kisara_app_settings_table.php',
    '2026_12_04_100006_create_nawasara_kisara_app_announcements_table.php',
    '2026_12_04_100007_add_announcement_id_to_nawasara_kisara_app_notifications.php',
    '2026_12_04_100009_create_nawasara_kisara_app_login_approvals_table.php',
    '2026_12_04_100010_add_has_screen_lock_to_nawasara_kisara_app_devices.php',
] as $m) {
    (require $root.'/packages/nawasara-asn-portal/database/migrations/'.$m)->up();
}

// ---- data: sakelar semua ASN, satu HP yang memenuhi syarat untuk A ----
$subA = '0b6f1c2e-1111-4a2b-9c3d-00000000000a';
$subB = '0b6f1c2e-1111-4a2b-9c3d-00000000000b';
DB::table('nawasara_kisara_app_settings')->insert(['key' => 'login_approval', 'value' => 'all', 'created_at' => now(), 'updated_at' => now()]);
DB::table('nawasara_kisara_app_devices')->insert([
    'sub' => $subA, 'nip' => '199001012015011001', 'fcm_token' => str_repeat('A', 40), 'platform' => 'android',
    'app_version_code' => 20, 'has_screen_lock' => true, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
]);
DB::table('nawasara_asn_portal_apps')->insert(['slug' => 'kisara-mail', 'name' => 'Kisara Mail', 'url' => 'https://mail.example.test', 'keycloak_client_id' => 'kisara-mail', 'launcher_icon' => 'kisara-mail', 'created_at' => now(), 'updated_at' => now()]);

// ---- token ----
$kcIp = '10.20.30.40';
$tokens = $app->make(TokenManager::class);
$tokKc = $tokens->create('uji keycloak', ['asn-portal.login-approval'], null, null, [$kcIp])['plaintext'];
$tokNoList = $tokens->create('uji tanpa allow-list', ['asn-portal.login-approval'])['plaintext'];
$tokExtra = $tokens->create('uji scope lebih', ['asn-portal.login-approval', 'asn-portal.mail.notify'], null, null, [$kcIp])['plaintext'];
$tokOther = $tokens->create('uji scope lain', ['asn-portal.mail.notify'], null, null, [$kcIp])['plaintext'];

$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kc = function (string $method, string $path, ?string $token, array $body = []) use ($http, $kcIp) {
    $server = ['REMOTE_ADDR' => $kcIp, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    if ($token !== null) { $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token; }
    $req = Request::create('/api/v1/login-approval'.$path, $method, [], [], [], $server, $body === [] ? null : json_encode($body));
    $res = $http->handle($req);
    $http->terminate($req, $res); // menjalankan defer(): push lalu kota

    return $res;
};
$json = fn ($res) => json_decode((string) $res->getContent(), true);
$create = fn (?string $sub = null) => $kc('POST', '/challenges', $tokKc, ['sub' => $sub ?? $subA, 'client_id' => 'kisara-mail', 'ip' => '10.1.2.3', 'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0 Safari/537.36']);

$appCtrl = $app->make(LoginApprovalController::class);
$asApp = function (string $sub, ?string $id = null, array $body = []) use ($appCtrl) {
    $req = Request::create('/x', $id === null ? 'GET' : 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode($body));
    $req->attributes->set('staff_sub', $sub);

    return $id === null ? $appCtrl->pending($req) : $appCtrl->answer($req, $id);
};

echo "\n=== token Keycloak (NFR-S12) ===\n";
$body = ['sub' => $subA, 'client_id' => 'kisara-mail', 'ip' => '10.1.2.3', 'user_agent' => 'x'];
$cek('tanpa token: 401', $kc('POST', '/challenges', null, $body)->getStatusCode() === 401);
$cek('Bearer token pengguna (JWT): 401', $kc('POST', '/challenges', 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJ4In0.c2ln', $body)->getStatusCode() === 401);
$cek('token scope lain: 403', $kc('POST', '/challenges', $tokOther, $body)->getStatusCode() === 403);
$cek('token tanpa IP allow-list: 403', $kc('POST', '/challenges', $tokNoList, $body)->getStatusCode() === 403);
$cek('token dengan scope tambahan: 403', $kc('POST', '/challenges', $tokExtra, $body)->getStatusCode() === 403);
$cek('tidak ada baris dibuat oleh yang ditolak', LoginApproval::count() === 0);

echo "\n=== 204 bila tidak memenuhi syarat ===\n";
$cek('ASN tanpa HP: 204', $create($subB)->getStatusCode() === 204);

echo "\n=== setujui, dibaca Keycloak sekali ===\n";
$res = $create();
$c1 = $json($res);
$cek('POST: 201 {id, number}', $res->getStatusCode() === 201 && isset($c1['id'], $c1['number']) && array_keys($c1) === ['id', 'number'], (string) $res->getContent());
$row = LoginApproval::find($c1['id']);
$cek('kota diisi setelah jawaban (jaringan privat dinamai lokal)', $row?->ip_city === 'Jaringan internal Pemkab', (string) $row?->ip_city);
$cek('IP tidak tersimpan di baris', ! str_contains(json_encode($row?->getAttributes()), '10.1.2.3'));
$pending = $json($asApp($subA))['data'] ?? [];
$cek('aplikasi A melihat permintaan, tanpa angka benar', count($pending) === 1 && $pending[0]['id'] === $c1['id'] && ! array_key_exists('number', $pending[0]) && in_array($c1['number'], $pending[0]['choices'], true), json_encode($pending));
$cek('client_icon dari katalog', ($pending[0]['client_icon'] ?? null) === 'kisara-mail');
$cek('aplikasi B tidak melihatnya', ($json($asApp($subB))['data'] ?? null) === []);
$cek('B menjawab id milik A: 404', $asApp($subB, $c1['id'], ['answer' => 'approve', 'number' => $c1['number']])->getStatusCode() === 404);
$cek('GET sebelum dijawab: pending', ($json($kc('GET', '/challenges/'.$c1['id'], $tokKc))['status'] ?? null) === 'pending');
$res = $asApp($subA, $c1['id'], ['answer' => 'approve', 'number' => $c1['number']]);
$cek('A menyetujui: 200 approved', $res->getStatusCode() === 200 && ($json($res)['data']['status'] ?? null) === 'approved');
$r1 = $kc('GET', '/challenges/'.$c1['id'], $tokKc);
$cek('GET pertama: approved', $r1->getStatusCode() === 200 && ($json($r1)['status'] ?? null) === 'approved');
$cek('GET kedua: 404 (sekali pakai)', $kc('GET', '/challenges/'.$c1['id'], $tokKc)->getStatusCode() === 404);
$cek('menjawab lagi: 409', $asApp($subA, $c1['id'], ['answer' => 'not_me'])->getStatusCode() === 409);

echo "\n=== batal setelah disetujui ===\n";
$c2 = $json($create());
$asApp($subA, $c2['id'], ['answer' => 'approve', 'number' => $c2['number']]);
$cek('DELETE setelah disetujui: 204', $kc('DELETE', '/challenges/'.$c2['id'], $tokKc)->getStatusCode() === 204);
$cek('lalu GET: 404, persetujuan tidak bisa dipakai', $kc('GET', '/challenges/'.$c2['id'], $tokKc)->getStatusCode() === 404);
$cek('status tetap approved di tabel (tidak berpindah)', LoginApproval::find($c2['id'])?->status === 'approved');

echo "\n=== angka salah ===\n";
$c3 = $json($create());
$wrong = $c3['number'] === 99 ? 98 : $c3['number'] + 1;
$res = $asApp($subA, $c3['id'], ['answer' => 'approve', 'number' => $wrong]);
$cek('angka salah: 422 wrong_number', $res->getStatusCode() === 422 && ($json($res)['error']['code'] ?? null) === 'wrong_number');
$cek('dicoba lagi dengan angka benar: 409', $asApp($subA, $c3['id'], ['answer' => 'approve', 'number' => $c3['number']])->getStatusCode() === 409);
$cek('Keycloak melihat denied', ($json($kc('GET', '/challenges/'.$c3['id'], $tokKc))['status'] ?? null) === 'denied');
$cek('kabar keamanan tertulis', DB::table('nawasara_kisara_app_notifications')->where('sub', $subA)->where('type', 'security.login_approval')->count() === 1);

echo "\n=== batas kirim ulang ===\n";
$res = $create();
$cek('permintaan ke-4 dalam 10 menit: 429 resend_limit + Retry-After', $res->getStatusCode() === 429 && ($json($res)['error']['code'] ?? null) === 'resend_limit' && (int) $res->headers->get('Retry-After') > 0, (string) $res->getContent());

echo "\n=== GET status tidak masuk log akses ===\n";
$before = DB::table('nawasara_api_access_logs')->where('method', 'GET')->count();
$kc('GET', '/challenges/'.$c3['id'], $tokKc);
$cek('tidak ada baris log akses untuk GET', DB::table('nawasara_api_access_logs')->where('method', 'GET')->count() === $before);
$cek('POST tetap tercatat', DB::table('nawasara_api_access_logs')->where('method', 'POST')->where('status', 201)->exists());

echo "\n".($gagal === 0 ? 'SEMUA LULUS' : "ADA {$gagal} YANG GAGAL")."\n";
exit($gagal === 0 ? 0 : 1);
