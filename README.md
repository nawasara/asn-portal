# nawasara/asn-portal

Backend untuk **Akun ASN** (`asn.ponorogo.go.id`), portal tempat setiap ASN Pemerintah Kabupaten Ponorogo mengelola akun SSO-nya: profil, cara masuk, perangkat, aplikasi yang terhubung, dan layanan kedinasan.

Portalnya sendiri aplikasi Astro yang terpisah. Paket ini memegang seluruh data dan aksinya: portal hanya berbicara dengan API Nawasara dan dengan Kisara (untuk masuk), tidak menyimpan kredensial ke sistem lain, dan tidak punya konten sendiri. Rencana lengkapnya ada di repo app: `docs/plan/plan-asn-portal-astro.md` §11 dan `docs/plan/persiapan-nawasara-akun-asn.md`.

Bekerja bersama `nawasara/api` (jalur JWT pegawai dan pembatas rute).

## Status v0.1.4

| Fitur | Status |
|---|---|
| `GET /account`: identitas dari token, daftar-izin | ✅ |
| `POST /account/actions/{passkey\|totp\|backup-codes}`: parameter `kc_action`, `max_age=0` bila login basi | ✅ |
| `POST /account/reauth`: parameter paksa masuk ulang | ✅ |
| Katalog aplikasi, FAQ, dokumen hukum berversi + endpoint publik | ✅ |
| Data awal dari portal lama (5 aplikasi, 7 bantuan) | ✅ `ContentSeeder` |
| Unggah ikon aplikasi (PNG/JPG/WebP) dari panel | ✅ |
| Halaman panel: Katalog Aplikasi, Bantuan, Dokumen Hukum (terbit dengan sudo + izin terpisah) | ✅ |
| Profil + kepegawaian (bila NIP ada di registry) | ✅ |
| Ringkasan keamanan, credential (passkey, autentikator, kode cadangan): lihat, ganti nama, hapus | ✅ |
| Perangkat (sesi): lihat, keluarkan satu, keluar dari semua perangkat lain | ✅ |
| Aktivitas: event login Keycloak + catatan portal, 90 hari | ✅ |
| Ubah nomor WhatsApp (verifikasi kode opsional, mati secara bawaan) | ✅ |
| Reset MFA tanpa login (email, WhatsApp bila email kosong) | ✅ |
| Email peringatan keamanan | ✅ lewat `nawasara/notification` |
| Email dinas: kotak pribadi + kotak OPD (PIC), webmail tanpa kata sandi, riwayat buka, ganti kata sandi pribadi, balasan otomatis, penerusan | ✅ |
| VPN: akun milik sendiri, unduh `.conf`, ajukan perpanjang | ✅ |
| Situs OPD: uptime, disk hosting, versi PHP, jumlah temuan keamanan | ✅ |
| Penyimpanan: kuota email dan hosting | ✅ |
| Menu 9 titik Kisara dari katalog: `GET /api/v1/kisara/launcher?nip=`, kolom `launcher_*`, disaring Akses Layanan Kisara | ✅ `LauncherSeeder` |
| Akses Layanan Kisara: satu daftar siapa boleh memakai layanan Kisara mana (Workspace, Mail, layanan berikutnya), tahap + kill switch + "buka untuk semua" per layanan, halaman panel, `GET /api/v1/kisara/access/{nip}?app=` | ✅ |
| Jumlah situs mati per minggu, "kosongkan ruang" email | ⏳ |
| Tiket RAKACA | ⏳ menyusul |

## Setup

```bash
composer require nawasara/asn-portal
php artisan migrate
php artisan db:seed --class="Nawasara\AsnPortal\Database\Seeders\PermissionSeeder"
# migrate di atas sudah menyalin daftar pilot Workspace ke Akses Layanan Kisara;
# boleh diulang kapan saja, tidak menimpa apa pun:
php artisan db:seed --class="Nawasara\AsnPortal\Database\Seeders\KisaraAccessImportSeeder"
php artisan db:seed --class="Nawasara\AsnPortal\Database\Seeders\ContentSeeder"
# isi menu 9 titik (sekali, saat menu mau dinyalakan; aman diulang)
php artisan db:seed --class="Nawasara\AsnPortal\Database\Seeders\LauncherSeeder"
```

`.env`:

```
# client OIDC portal di realm asn-productions; boleh daftar dipisah koma
# (mis. asn-portal-production,kisara-android agar aplikasi Kisara memakai endpoint akun)
ASN_PORTAL_KC_CLIENT=asn-portal
# client yang sama WAJIB juga ada di daftar ini, kalau tidak token ditolak lebih awal
NAWASARA_STAFF_KC_CLIENTS=nawasara-panel,asn-portal,kisara-mail
# client Kisara Mail (patra.ponorogo.go.id); kosong = rute /mail/* menolak semua
ASN_PORTAL_MAIL_KC_CLIENT=kisara-mail
# client aplikasi Kisara Mobile; kosong = rute /kisara-app/* menolak semua (juga daftarkan di NAWASARA_STAFF_KC_CLIENTS)
KISARA_APP_KC_CLIENT=kisara-android
KISARA_APP_RATE_PER_MINUTE=60     # per sub, bawaan 60 (NFR-S02)
KISARA_APP_DIRECTORY_RATE_PER_MINUTE=30  # Direktori ASN per sub, bawaan 30 (NFR-S14)
KISARA_APP_TTE_VERIFY_PER_HOUR=10  # Cek TTE: verifikasi PDF per sub per jam (FR-36)
KISARA_APP_TTE_STATUS_PER_HOUR=10  # Cek TTE: cek status akun per sub per jam (FR-37)
KISARA_APP_TTE_MAX_UPLOAD_MB=10    # PDF terbesar yang diterima POST /tte/verify
KISARA_APP_TTE_RECORD_OWN_CERT=false  # D-25: catat dan tampilkan masa berlaku sertifikat ASN sendiri (bawaan mati)
KISARA_APP_TTE_REMINDER_PER_HOUR=5 # POST /tte/reminder per sub per jam (semua percobaan, termasuk NIK tidak cocok)
KISARA_APP_TTE_VERIFY_SLOTS=3      # verifikasi yang boleh berjalan bersamaan (aplikasi + panel); berikutnya 503 tte_busy
KISARA_APP_DEVICE_STALE_DAYS=35   # HP yang tidak membuka aplikasi selama ini dihapus penjadwal harian 04:00 WIB; minimal 31
KISARA_APP_MIN_VERSION_CODE=0          # versi minimum (version code Android); 0 = tanpa batas. Hanya bawaan: nilai dari halaman Aplikasi Kisara (tabel nawasara_kisara_app_settings) didahulukan
KISARA_APP_NOTIFICATION_RETENTION_DAYS=30  # lama kabar disimpan (hari); penjadwal harian 03:50 WIB menghapus yang lebih lama, per 1000 baris
KISARA_APP_RECOMMENDED_VERSION_CODE=0  # versi yang disarankan; 0 = tanpa kartu pembaruan
KISARA_APP_SUPPORT_URL=https://rakaca.ponorogo.go.id   # tautan bantuan untuk layar versi/galat (bawaan)
KISARA_APP_PUBLIC_RATE_PER_MINUTE=60   # per IP untuk /kisara-app/public/config
KISARA_APP_NEW_LOGIN_ENABLED=true      # detektor masuk dari perangkat baru (tiap 30 detik)
KISARA_APP_NEW_LOGIN_SALT=             # rahasia hash prefiks jaringan; kosong = APP_KEY; mengganti = semua jaringan dianggap baru
KISARA_APP_NEW_LOGIN_WINDOW_DAYS=90    # kombinasi (klien, jaringan) dianggap baru bila tidak terlihat selama ini
KISARA_APP_NEW_LOGIN_PAGE_SIZE=100     # event per halaman admin API
KISARA_APP_NEW_LOGIN_MAX_PER_RUN=500   # event maks per putaran
KISARA_APP_LOGIN_APPROVAL_MIN_VERSION_CODE=   # version code Android pertama yang bisa menjawab persetujuan masuk (FR-27); kosong = 2147483647, tidak ada HP yang memenuhi (aman). Isi saat rilis aplikasi T-64
KISARA_APP_LOGIN_APPROVAL_RATE_PER_MINUTE=6000  # panggilan Keycloak per menit per token API ke /login-approval/* (puncak pagi dengan mode semua ASN)

# opsional, bawaannya sudah benar untuk produksi
ASN_PORTAL_KC_REALM=              # kosong = client Keycloak bawaan (Vault `keycloak`)
ASN_PORTAL_WA_VERIFICATION=false  # verifikasi nomor WA dengan kode; gateway WAGO masih mati
ASN_PORTAL_WA_VAULT_GROUP=whatsapp
ASN_PORTAL_OTP_TTL_MINUTES=15
ASN_PORTAL_ACTIVITY_DAYS=90
ASN_PORTAL_MAIL_FORWARD_DOMAINS=ponorogo.go.id   # tujuan penerusan email yang diizinkan, pisahkan koma
ASN_PORTAL_BACKUP_CODES=false   # kode cadangan; nyalakan HANYA setelah alur login realm menerimanya (lihat di bawah)
ASN_PORTAL_LAUNCHER_ALL_APPS_URL=https://asn-account.ponorogo.go.id/apps   # tautan "Semua aplikasi" di menu 9 titik
ASN_PORTAL_LAUNCHER_WORKSPACE_URL=https://docs.ponorogo.go.id              # dipakai LauncherSeeder untuk Docs/Sheets/Slides/Drive
ASN_PORTAL_LAUNCHER_RATE_PER_MINUTE=300
```

Prasyarat di luar paket ini:

- Client admin Keycloak (Vault `keycloak`) butuh role `view-users`, `manage-users`, dan `view-events` di realm pegawai: membaca dan menghapus credential, mengeluarkan sesi, membaca event.
- **Save events** menyala di realm pegawai, dengan masa simpan minimal `ASN_PORTAL_ACTIVITY_DAYS`. Tanpa itu layar Aktivitas hanya berisi catatan portal.
- Server portal punya **token `nws_` sendiri** dengan scope `asn-portal.mfa.reset` saja dan daftar IP berisi IP server portal. Token ini satu-satunya kredensial portal ke Nawasara selain client OIDC-nya.
- Kotak email ditautkan ke NIP di WHM Ryder (External Authentication, provider `kisara`); itu sumber utama. Kotak bersama yang belum ditautkan bisa didaftarkan di registry sebagai aset `email` dengan PIC-nya. Situs memakai aset `domain`/`subdomain`/`hosting`/`hosting_account`/`application`. Tanpa penugasan, halaman Email OPD dan Situs kosong.
- Akun VPN dicari lewat `users.keycloak_id`; akun yang dibuat sebelum pemilihan pemilik dari direktori Keycloak dan belum punya pemilik tidak muncul.
- Required action `webauthn-register-passwordless`, `CONFIGURE_TOTP`, dan `CONFIGURE_RECOVERY_AUTHN_CODES` aktif di realm.

Tambahkan ke `resources/css/app.css`, kalau tidak semua kelas Tailwind halaman panel tidak ter-compile:

```css
@source "../../vendor/nawasara/asn-portal";
```

## Endpoint

Prefix `/api/v1/asn-portal`.

### Akun (butuh login)

Middleware: `api.staff.identity` → `api.client:<ASN_PORTAL_KC_CLIENT>` → batas per `sub`. Nilai env boleh satu client atau daftar dipisah koma (spasi dan entri kosong dibuang); daftar kosong menolak semua. Token client lain 403 `client_not_allowed`.

| Metode | Path | Isi |
|---|---|---|
| GET | `/account` | `sub`, `name`, `nip`, `username`, `email`, `email_verified`, `signed_in_at` |
| POST | `/account/actions/{action}` | `{ action, authorize_params }` |
| POST | `/account/reauth` | `{ authorize_params: { max_age: 0 } }` |
| GET | `/account/profile` | nama, email, WhatsApp ter-mask, kepegawaian |
| GET | `/account/security` | jumlah passkey/autentikator, kode cadangan, saran pemeriksaan, jumlah sesi |
| GET | `/account/credentials` | passkey, autentikator, kunci keamanan, kode cadangan (tanpa password) |
| PATCH | `/account/credentials/{id}` | ganti nama |
| DELETE | `/account/credentials/{id}` | 🔒 hapus; 409 `last_authenticator` untuk autentikator terakhir |
| GET | `/account/sessions` | perangkat + aplikasi per sesi, sesi ini di atas |
| DELETE | `/account/sessions/{id}` | keluarkan satu |
| POST | `/account/sessions/logout-others` | 🔒 keluarkan semua kecuali sesi ini |
| GET | `/account/activity` | event login + catatan portal, terbaru dulu |
| POST | `/account/whatsapp` | 🔒 `{number}` → `saved` atau `code_sent` |
| POST | `/account/whatsapp/verify` | 🔒 `{number, code}` |
| GET | `/account/mailboxes` | kotak pribadi + kotak OPD yang dipegang: kuota, terpakai, PIC lain |
| POST | `/account/mailboxes/{address}/webmail` | URL masuk webmail sekali pakai |
| GET | `/account/mailboxes/{address}/access` | kotak OPD saja: siapa membukanya lewat portal, 90 hari |
| PUT | `/account/mailboxes/{address}/password` | 🔒 kotak pribadi saja, `{password}` minimal 12 karakter |
| GET/PUT/DELETE | `/account/mailboxes/{address}/auto-reply` | `{subject, body, start?, stop?}` |
| GET | `/account/mailboxes/{address}/forwarders` | daftar alamat tujuan |
| POST | `/account/mailboxes/{address}/forwarders` | 🔒 `{destination}`; 422 `destination_not_allowed` di luar domain izin |
| DELETE | `/account/mailboxes/{address}/forwarders` | `{destination}` |
| GET | `/account/vpn` | akun VPN milik sendiri, `last_handshake_at`, `renew_requested_at` |
| POST | `/account/vpn/{id}/config` | 🔒 `{filename, config}`; QR dirender portal dari isi yang sama |
| POST | `/account/vpn/{id}/renew-request` | tandai minta perpanjang untuk admin |
| GET | `/account/sites` | situs yang dipegang + uptime, hosting, PHP, jumlah temuan, `cpanel` |
| POST | `/account/sites/{host}/cpanel` | URL login cPanel sekali pakai (`recent-auth`); 404 bila bukan PIC akun cPanel itu |
| GET | `/account/servers` | server/VM Proxmox yang dipegang sebagai PIC + status, CPU, memori, disk, uptime, IP, `console` |
| POST | `/account/servers/{vmid}/console` | tautan console container sekali pakai (`recent-auth`); 404 bila bukan PIC |
| GET | `/account/storage` | `personal` (kotak pribadi pertama), `mailboxes` (sisanya), `hosting` |

🔒 = `api.recent-auth`: login lebih tua dari `ASN_PORTAL_RECENT_AUTH_SECONDS` dijawab 401 `reauth_required`.

### Kisara Mail (butuh login)

Middleware: `api.staff.identity` → `api.client:<ASN_PORTAL_MAIL_KC_CLIENT>` → batas per `sub` (`ASN_PORTAL_MAIL_RATE_PER_MINUTE`, bawaan 120).

| Metode | Path | Isi |
|---|---|---|
| GET | `/mail/mailboxes` | `[{address, kind: personal\|shared, role}]` — sumber sama dengan `/account/mailboxes` |
| GET | `/mail/directory?q=` | buku alamat ASN untuk saran penerima: `[{name, unit, email}]`, maks 10, minimal 2 huruf; hanya mailbox pribadi (1 NIP); **tanpa NIP** |
| POST | `/mail/mailboxes/{address}/opened` | 204; mencatat `mailbox_opened` (channel `kisara-mail`). 503 `audit_unavailable` bila jejak gagal ditulis — Kisara Mail lalu menolak membuka mailbox bersama |
| POST | `/mail/mailboxes/{address}/pgp-events` | `{type, fingerprint?, target_sub?}` → 204; mencatat `mailbox_pgp_event` (tipe dari daftar-izin `PgpEvent::TYPES`, 422 bila lain). Aturan sama dengan `opened`: 503 `audit_unavailable` → Kisara Mail menolak aksi kunci untuk mailbox bersama |
| POST | `/mail/mailboxes/{address}/webmail` | `{url, expires_in}` — jalan keluar ke Roundcube (FR-24); **kode yang sama** dengan tombol webmail Akun Kisara (`MailboxController::webmail`), jadi aturan dan jejak `webmail_opened`-nya identik |

### Aplikasi Kisara Mobile (butuh login)

Middleware: `api.staff.identity` → `api.client:<KISARA_APP_KC_CLIENT>` → batas per `sub` (`KISARA_APP_RATE_PER_MINUTE`). Prefiks `/api/v1/kisara-app`.

| Metode | Path | Isi |
|---|---|---|
| GET | `/me` | `{name, nip, opd, avatar_initials, is_pic, modules:[{key,enabled,stage}], min_version_code, recommended_version_code, login_approval, teasers}` untuk ASN aktif. `login_approval` (bool, FR-31): true bila persetujuan masuk mencakup ASN ini, yaitu mode `all`, atau mode `pilot` dan NIP lolos `KisaraAccess::allows` untuk app `kisara-app-login-approval`; selalu false untuk akun peninjau toko dan saat mode `off`. Aturan cakupan sama dengan yang dipakai `LoginApprovals` (tanpa cek perangkat atau versi), hanya membaca pengaturan dan Akses Layanan, tanpa panggilan keluar. `teasers` selalu objek: `{"attendance":{"interested":bool}}` hanya bila sakelar admin `attendance_teaser` menyala dan modul `attendance` belum terbuka untuk ASN itu, selain itu `{}` (FR-26). `interested` dari tabel `nawasara_kisara_app_attendance_interests`; pencarian yang gagal dicatat (`kisara_app.me teaser lookup failed`) dan ubin dihilangkan. `modules` dari Akses Layanan Kisara: app `kisara-app-attendance` dan `kisara-app-pilot` muncul sebagai `attendance` dan `pilot` di `modules[].key` (`enabled` mengikuti `KisaraAccess::allows`: kill switch mematikan semua, `open_to_all` membuka semua, selain itu baris per NIP). `is_pic` true bila ASN PIC satu aset aktif di Registry (tanpa Registry: false). 403 `not_eligible` bila bukan ASN (username bukan NIP 18 digit) atau akun Keycloak nonaktif; 403 `client_not_allowed` bila `azp` bukan klien aplikasi. `opd` memakai snapshot SIMAS Registry bila paket Registry terpasang, selain itu `null` |
| GET | `/home` | `{data:{attention:[{kind,title,body,action:{route,label}}]}}`, bentuk mengikuti `contract/kisara-app/home.json` di repo aplikasi. Jenis: `security_passkey_missing` (tanpa passkey), `security_2fa_off` (tanpa aplikasi autentikator; sumber sama dengan `/account/security`), `vpn_expiring` (akun VPN milik ASN berakhir dalam 0 sampai 14 hari, yang paling dekat saja), `security_notice_unacknowledged` (kabar `security.new_login` 7 hari terakhir yang belum dijawab lewat `/notifications/{id}/ack`; dibaca saja tidak cukup). `pic_alert_open` (jumlah alert `uptime.monitor.down` yang masih menyala pada situs yang dipegang PIC; tanpa paket alerting/uptime: tidak muncul). Tiap sumber yang gagal dicatat (`kisara_app.home source failed`) dan hanya butirnya yang dilewati. Kosong: `attention: []`. Dipetakan ke `sub` token Juga `tte`: blok status TTE milik ASN sendiri atau `null` (lihat **Cek TTE** di bawah); peringatannya juga muncul sebagai butir `tte_warning` (rute `/services-launcher/tte`, diletakkan sesudah `vpn_expiring`). Aplikasi lama mengabaikan jenis yang tidak dikenal |
| GET | `/launcher` | Bentuk sama dengan `/kisara/launcher` (`sections`, `items`, `all_apps`), disaring audiens dan Akses Layanan Kisara untuk NIP dari token, dengan ETag dan 304 yang sama. Pembentuknya `LauncherCatalog`, dipakai bersama `LauncherController` server-ke-server. Khusus aplikasi ada bagian ketiga `regional` (label `launcher.regional_label`, bawaan "Aplikasi Perangkat Daerah"): aplikasi yang tampil di Portal ASN (aktif, `show_in_portal`, tautan http/https) tanpa `launcher_section`, untuk semua ASN seperti di Portal ASN (`launcher_audience` tidak berlaku di sini), urut `sort_order` lalu nama, `order` dilanjutkan setelah item Kisara. Produk Kisara dikecualikan lewat awalan slug `launcher.regional_exclude_slug_prefixes` (bawaan `kisara-`, mis. `kisara-workspace`). `/kisara/launcher` tidak pernah memuat bagian ini. 403 `not_eligible` bila username bukan NIP |
| POST | `/devices` | `{token, platform?, app_version_code?, device_label?, has_screen_lock?}` (`has_screen_lock`: `true`/`false`, `1`/`0` atau teks `"true"`/`"false"`; nilai lain 422; tidak dikirim = tidak diketahui, dianggap tanpa kunci layar) mendaftarkan HP untuk kabar. 201 `{data:{registered_at}}` bila token baru, 200 bila sudah ada (`last_seen_at` diperbarui, `revoked_at` dikosongkan bila sesi Keycloak-nya baru). Baris yang dicabut dengan `sid` yang sama, atau token tanpa `sid` (sesi diakhiri pengguna atau admin, access token belum kedaluwarsa), **tetap dicabut**: 403 `session_revoked`, dicatat `kisara_app.device.register_rejected`. Token yang sama milik `sub` lain **pindah** ke `sub` ini (satu HP satu akun; token unik, tidak pernah aktif di dua akun), dicatat sebagai peringatan `kisara_app.device.moved`. `token` 32 sampai 255 karakter `[A-Za-z0-9_:-]`, `platform` `android` (bawaan) atau `ios`, `device_label` maks 60 karakter (karakter kontrol dibuang). 422 bila token kosong atau bukan bentuk FCM; 403 `not_eligible` bila bukan ASN. Maks 10 HP per akun (yang terlama dihapus). Token tidak pernah dikembalikan atau dicatat penuh (log hanya 8 karakter terakhir) |
| DELETE | `/devices` | `{token}` melepas HP milik `sub` ini. 204 selalu, termasuk bila token tidak ada atau bukan milik akun ini |
| GET | `/notifications?page=` | Kotak kabar, 20 per halaman, terbaru dulu: `{data:[{id (UUID),type,title,body,data,read_at,acked_at,ack_answer,created_at}], meta:{unread (seluruh kotak),current_page,last_page,per_page,total,retention_days}}`. Selalu terisi apa pun sakelar push |
| PATCH | `/notifications/{id}/read` | Menandai dibaca, `read_at` tetap yang pertama bila diulang. 404 `not_found` bila bukan milik `sub` ini |
| PATCH | `/notifications/read-all` | `{data:{updated,unread:0}}` |
| POST | `/notifications/{id}/ack` | `{answer: mine\|not_mine}` jawaban ASN atas kabar keamanan ("Ini saya" / "Bukan saya"). Disimpan di `acked_at` dan `ack_answer` baris kabar, sekaligus menandai dibaca; jawaban berikutnya menimpa yang lama. 200 `{data:<kabar>}`. 404 `not_found` bila bukan milik `sub` ini; 422 `not_security` bila jenisnya bukan `security.*`; 422 `invalid_answer` / `unknown_field` untuk isi yang salah. Dicatat `kisara_app.notification.acked` |
| POST | `/notifications/test` | Satu kabar uji ke HP milik pemanggil saja (kotak terisi, push ke semua HP aktif). 202 `{data:{id}}`. Maks 3 per jam per `sub`, ke-4 dibalas 429 (limiter `nawasara-kisara-app-test-notification`) |
| GET | `/notification-preferences` | `{data:{preferences:[{key,group,label,description,enabled,locked}]}}`. Kunci: `security.new_login`, `security.credential_changed` (`locked`), `mail.new:<alamat>` (satu per mailbox milik ASN), `vpn.expiring`, `pic.alert`, `announcement`. Daftar topik hanya di `NotificationTopics` |
| PATCH | `/notification-preferences` | `{"<key>": true/false}` mengubah hanya kunci yang dikirim, jawaban sama dengan GET. 422 `unknown_topic` (termasuk `mail.new:` mailbox orang lain), `topic_locked`, `invalid_value`; 403 `not_eligible` |
| GET | `/login-approvals/pending` | Permintaan persetujuan masuk milik `sub` yang masih terbuka (FR-27), terbaru dulu, maks 10: `{data:[{id, client_name, client_icon?, browser, os, approx_city, created_at, expires_at, choices:[3 angka]}]}`. `client_name`/`client_icon` dari katalog aplikasi (`keycloak_client_id` → `name`, `launcher_icon`; kunci ikon sama dengan launcher, dihilangkan bila tidak ada); tanpa katalog `client_name` = client id. Angka yang benar dan IP tidak pernah dikirim |
| POST | `/login-approvals/{id}` | `{answer: approve\|not_me, number}` (`number` wajib untuk `approve`; field lain 422). 200 `{data:{status: approved\|denied}}`; 404 `not_found` bila bukan milik `sub` atau tidak ada; 409 `already_finished` (`details.status`) bila sudah selesai, kedaluwarsa, atau HP lain menjawab lebih dulu; 422 `wrong_number` bila angka salah (permintaan langsung `denied`, tidak bisa dicoba lagi). Sidik jari/kunci layar diperiksa aplikasi sebelum `approve`. Penolakan mengirim kabar keamanan `security.login_approval` (selalu aktif, `data: {type: devices}`), dan satu kabar lagi saat jeda 1 jam dimulai |
| PUT | `/teasers/attendance/interest` | ASN meminta dikabari saat presensi siap (FR-26). Tanpa isi; akun = `sub` token. 204 selalu, idempoten (satu baris per `sub`, indeks unik). 404 `not_found` bila sakelar `attendance_teaser` mati; 403 `not_eligible` bila bukan ASN. Log `attendance_interest.recorded` (`sub_hash` = HMAC-SHA256 `sub` dengan `APP_KEY`, 16 karakter; `outcome` `created`/`unchanged`), tanpa `sub` mentah |
| DELETE | `/teasers/attendance/interest` | Membatalkan minat. 204 selalu, idempoten. 404 bila sakelar mati. Log `attendance_interest.cancelled` (`sub_hash`, `outcome` `removed`/`unchanged`) |
| GET | `/directory?q=&opd=&page=` | Direktori ASN (FR-28, D-17): `{data:[{id, name, jabatan, opd}], meta:{page, has_more}}`, 20 per halaman, `page` 1..1000. `q` dipangkas; hanya angka (spasi diabaikan) = awalan NIP 6..18 digit, selain itu teks ≥ 3 karakter (maks 100, maks 5 kata; tiap kata harus cocok dengan nama, jabatan, atau OPD). `q` lebih pendek, `page` atau `opd` salah: 422 `validation_failed` (`details.field`). Tanpa `q`: daftar awal urut OPD lalu nama. `opd` = `id` dari `/opds` (kode OPD Registry). `id` baris bukan NIP: satu blok AES-256 berisi id internal, kunci diturunkan dari `APP_KEY` (ganti `APP_KEY` = semua id lama tidak berlaku). Sumber Direktori SIMAS: `nawasara_keycloak_users` (aktif, username NIP 18 digit, bukan NIP pengganti peninjau) + `nawasara_registry_simas_profiles` + `nawasara_registry_opd`; tanpa paket Registry kosong. Peninjau toko selalu mendapat daftar kosong. Batas 30/menit per `sub` (limiter `nawasara-kisara-app-directory`, `KISARA_APP_DIRECTORY_RATE_PER_MINUTE`), 429 bila lewat. Tanpa ekspor. Log `kisara_app.directory searched` (`query_kind`, `query_length`, `opd_filter`, `page`, `results`, `has_more`, `duration_ms`, `sub`), tanpa kata kunci, NIP, atau email |
| GET | `/directory/{id}` | `{data:{name, nip, jabatan, unit, opd, email, email_is_official}}`. `email` = mailbox Kisara Mail pribadi (tautan cPanel ke NIP itu saja, akun surat masih ada; `email_is_official: true`), selain itu email akun SSO walau pribadi (`false`), atau `null`. 404 `not_found` bila id tidak dikenal, palsu, atau orangnya tidak tampil. Batas sama dengan `/directory`. Log `kisara_app.directory viewed` (`found`, `sub`, `duration_ms`) |
| POST | `/tte/verify` | Cek keaslian dokumen TTE (FR-36). Lihat **Cek TTE** di bawah |
| POST | `/tte/status` | Status akun TTE milik pemanggil (FR-37). Lihat **Cek TTE** di bawah |
| POST | `/tte/reminder` | Menyalakan pengingat masa berlaku TTE dengan NIK (FR-37b, D-27). Lihat **Cek TTE** |
| DELETE | `/tte/reminder` | Mematikan pengingat; NIK dan tanggal dihapus seketika |
| GET | `/opds` | `{data:[{id, name}]}`: OPD yang punya minimal satu ASN di direktori, urut nama; `id` = kode OPD. Di-cache 1 jam (`nawasara-asn-portal:kisara-app:directory-opds`) |

#### Cek TTE (FR-36, FR-37, FR-38, D-21..D-24)

Lewat **Esign Client Service BSrE** di jaringan internal Pemkab (http, Basic Auth), kredensial di **Vault grup `esign`** (`url` tanpa `/api/v2`, `username`, `password`; grup didaftarkan di `nawasara/vault`, tombol uji memanggil `EsignClient@testConnection`). Batas waktu: verifikasi 90 dtk (terukur 27 dtk untuk 2,9 MB), status 15 dtk, sambung 5 dtk; tanpa ikut pengalihan. Galat koneksi, batas waktu, 5xx, 401/403/408/429, pengalihan, dan badan bukan JSON (termasuk 400 teks "Gagal kirim download dokumen : Internal Server Error" saat BSrE gangguan) = `unavailable`, **tidak pernah** "tidak terdaftar". Log hanya operasi, status HTTP, hasil, durasi; tidak pernah NIK, email, berkas, sandi, kredensial, atau URL layanan.

`POST /tte/verify` (throttle `nawasara-kisara-app-tte-verify`, 10/jam per `sub`):

- Batas serentak: paling banyak `KISARA_APP_TTE_VERIFY_SLOTS` (3) verifikasi berjalan bersamaan untuk aplikasi dan panel (kunci cache `nawasara-asn-portal:tte-verify-slot-{n}`, diambil sebelum berkas dibaca, dilepas di `finally`, kedaluwarsa sendiri 150 dtk). Semua terpakai: langsung 503 `tte_busy`, aplikasi menampilkan "Pemeriksaan sedang penuh, coba lagi sebentar lagi."
- Permintaan: `multipart/form-data` dengan `file` (PDF) dan `password` opsional (teks ≤ 256 bita; selain teks, mis. larik, 422 `validation_failed` field `password`), atau badan mentah `Content-Type: application/pdf` (tanpa sandi) yang **wajib** punya `Content-Length` ≤ batas (diperiksa sebelum badan dibaca; tanpa panjang, mis. chunked: 411 `length_required`). Field lain 422.
- 200 `{data:{conclusion, description, signature_count, signatures:[{signer_name, signed_at, reason, location, integrity_valid, certificate_trusted, modified, timestamp_by, timestamped_at, cert_not_before, cert_not_after, cert_expired_after_signing}], own_certificate_recorded}}`. `conclusion` kode dari BSrE (`VALID`, `NO_SIGNATURE`, lainnya = tidak sah/berubah; bukan kode = `UNKNOWN`). Waktu ISO-8601 UTC atau `null`; teks `"null"` dari BSrE jadi `null`. Tanda tangan urut terlama dulu. `cert_*` = sertifikat penanda tangan (bukan rantai CA). `cert_expired_after_signing` = sertifikat sudah berakhir tetapi tanda tangan dibuat saat masih berlaku. `own_certificate_recorded` = masa berlaku sertifikat ASN sendiri yang baru dicatat (ISO-8601) atau `null`; **selalu `null` selama `KISARA_APP_TTE_RECORD_OWN_CERT` mati (D-25, bawaan)**. Bila menyala, dicatat bila tanda tangan utuh, tepercaya, tidak berubah, dan nama sertifikat = nama ASN di token setelah huruf besar/kecil, tanda baca, dan gelar dibuang (`TteNames`); disimpan yang paling akhir.
- 411 `length_required` · 413 `file_too_large` · 422 `validation_failed` (`details.field`: `file`, `password`, `unknown`) · 422 `not_pdf` (tidak ada `%PDF-` di 1024 bita pertama) · 422 `password_required` / `password_invalid` (BSrE menolak PDF yang punya `/Encrypt`) · 503 `tte_busy` / `tte_unavailable` · 403 `not_eligible`.
- Berkas hanya di memori selama permintaan. Log `tte.verify completed` (`source`, `outcome`, `signature_count`, `size_kb`, `with_password`, `duration_ms`).

`POST /tte/status` (throttle `nawasara-kisara-app-tte-status`, 10/jam per `sub`):

- Permintaan tanpa isi. Field apa pun (termasuk `nik`): 422 `validation_failed`, `details.field` = `unknown` (D-26: NIK tidak dipakai di aplikasi).
- Hanya akun sendiri (D-22) dan hanya dengan email dinas (D-26, berakhiran persis `@ponorogo.go.id`, huruf besar/kecil diabaikan, tanpa subdomain): semua mailbox Kisara Mail pribadi NIP token (`MailboxDirectory::personalAddresses`: tertaut hanya ke NIP itu dan masih ada di WHM; mailbox yang bagian lokalnya memuat kata nama ASN, minimal 3 huruf tanpa gelar, didahulukan, sisanya urut abjad), lalu klaim `email` token **hanya bila `email_verified` bernilai `true`**. Kata nama diambil dari klaim `name` token. BSrE ditanya paling banyak 3 kali per permintaan (pemilik 3 mailbox pribadi atau lebih tidak ditanya dengan email akun); `checked.emails` = jumlah yang ditanya. Email lain tidak pernah dikirim ke BSrE. Bila pencarian mailbox gagal dan hasilnya akan `NOT_REGISTERED` atau `NO_OFFICIAL_EMAIL`: 503 `tte_unavailable`, tidak ada yang disimpan. Status pertama yang bukan `NOT_REGISTERED` dipakai. Bila ada email yang tidak terjawab dan tidak ada yang terdaftar: 503, bukan `NOT_REGISTERED`.
- 200 `{data:{status, matched_by: email|null, masked_identity, checked:{emails}, checked_at, cert_not_after, cert_recorded_at}}`. `status`: `ISSUE`, `EXPIRED`, `RENEW`, `WAITING_FOR_VERIFICATION`, `NEW`, `NO_CERTIFICATE`, `NOT_REGISTERED`, `SUSPEND`, `REVOKE`, `UNKNOWN`, atau **`NO_OFFICIAL_EMAIL`** (bukan dari BSrE: ASN tidak punya email dinas, BSrE tidak dipanggil, `checked.emails` 0, `checked_at` null, tidak disimpan). `masked_identity`: bagian lokal ≥ 7 karakter: dua huruf pertama + `***` + dua huruf terakhir (`pr***go@ponorogo.go.id`); ≤ 6 karakter: huruf pertama + `***` (`a***@ponorogo.go.id`). `cert_not_after`/`cert_recorded_at` selalu `null` selama D-25 mati. Peninjau toko selalu `NO_OFFICIAL_EMAIL`.
- 503 `tte_unavailable`.
- Email tidak disimpan dan tidak masuk log. Yang disimpan (tabel `nawasara_kisara_app_tte_states`, satu baris per `sub`): status terakhir dari BSrE, `matched_by`, waktu cek, dan (hanya bila D-25 menyala) masa berlaku sertifikat dari verifikasi dokumen sendiri.

`POST /tte/reminder` (FR-37b, D-27; throttle `nawasara-kisara-app-tte-reminder`, 5/jam per `sub`, semua percobaan dihitung):

- Permintaan JSON `{nik}` (16 angka). Field lain atau NIK salah bentuk: 422 `validation_failed` (`details.field` `nik`/`unknown`). Bukan ASN atau peninjau toko: 403 `not_eligible`.
- Server memanggil Esign Client `GET /api/user/profile/{nik}` (Basic Auth, 15 dtk). **Hanya diterima bila `data.nip` profil = NIP token**; selain itu (termasuk profil tidak ada) 422 `nik_mismatch` "NIK ini tidak cocok dengan akun Anda." tanpa data profil apa pun. Esign Client tidak terjangkau (termasuk 400 teks "Gagal :null"): 503 `tte_unavailable`.
- 200 `{data:{cert_not_after: "Y-m-d"|null, masked_nik: "••••••••••••1234", reminder: true}}`. `cert_not_after` = `berlaku_sampai` terjauh dari `sertifikat[]` (tanggal kalender WIB). Nama, email, DN, PEM, dan serial dari profil dibuang dan tidak pernah disimpan, dikembalikan, atau dicatat.
- Tabel `nawasara_kisara_app_tte_reminders` (satu baris per `sub`): NIK **terenkripsi** dengan `APP_KEY` (`Crypt`), empat digit terakhir untuk tampilan, tanggal, waktu cek, daftar pengingat terkirim. NIK tidak pernah masuk log dan tidak pernah dikirim balik utuh.
- `DELETE /tte/reminder`: 204, baris (NIK + tanggal) dihapus seketika.
- Penjadwal: `refresh-tte-reminders` Senin 02:30 WIB membaca ulang tanggal dari BSrE satu per satu (jeda 0,2 dtk; gagal = tanggal lama dipertahankan; NIK yang tak bisa didekripsi setelah `APP_KEY` diganti = pengingat dihapus). `notify-tte-reminders` tiap hari 07:05 WIB: kabar topik `security.tte_expiring` (selalu aktif, kanal keamanan; push `type` = `security.tte_expiring`, data kotak `{type:"tte", route:"/services-launcher/tte"}`) pada 30, 14, 7, 1 hari kalender WIB sebelum tanggal: "TTE Anda berakhir N hari lagi" / "TTE Anda berakhir besok", isi "Perpanjang sertifikat sebelum 13 Des 2028.". Tiap ambang sekali per tanggal (compare-and-set di baris), sertifikat diperpanjang = daftar baru.
- **Kebijakan privasi wajib menyebut pemrosesan NIK ini** (sukarela, terenkripsi, untuk pengingat, dihapus saat dimatikan).

`/tte/status` dan blok `tte` `/home` menambah `cert_not_after` (Y-m-d WIB), `days_left`, `reminder` (bool), dan di `/tte/status` `masked_nik`, bila pengingat ada. Peringatan `expiring_soon` (≤ 30 hari) dan `expired` (tanggal lewat, tanpa cek `ISSUE` sesudahnya) berasal dari tanggal pengingat; perekaman dari dokumen sendiri (D-25) tetap mati.

Halaman panel: cek status dengan NIK juga menampilkan "Berlaku sampai" dari profil BSrE (audit tetap sama).

Blok `tte` di `GET /home` (`TteHomeState`), `null` bila belum ada yang diketahui:

```json
{"status": "ISSUE", "status_checked_at": "2026-12-16T01:00:00+00:00", "cert_not_after": "2027-01-15",
 "cert_recorded_at": "2026-12-10T03:00:00+00:00", "days_left": 30, "reminder": true, "warn": "expiring_soon",
 "warn_key": "expiring_soon:2027-01-15:ISSUE", "refresh_due": false}
```

`warn` (urutan prioritas): `revoked`, `suspended`, `expired` dari status terakhir `REVOKE`/`SUSPEND`/`EXPIRED`; selain itu `null`. **Hanya bila `KISARA_APP_TTE_RECORD_OWN_CERT` menyala (D-25)**: juga `expired` bila masa berlaku tercatat sudah lewat dan tidak ada cek `ISSUE` sesudahnya, dan `expiring_soon` bila ≤ 30 hari lagi (hari kalender WIB, `days_left`). Selama mati, `cert_not_after`, `cert_recorded_at`, dan `days_left` selalu `null` dan blok hanya ada bila sudah pernah ada status. `warn_key` berubah bila keadaannya berubah: aplikasi menyimpan kunci kartu yang ditutup dan menampilkannya lagi bila kuncinya lain. `refresh_due` = cek terakhir ≥ 24 jam lalu (hanya bila sudah pernah cek): aplikasi menyegarkan diam-diam dengan `POST /tte/status`. `/home` sendiri tidak pernah memanggil BSrE.

Halaman panel **Cek TTE** (`/nawasara-asn-portal/tte`, izin `asn-portal.tte.check`): verifikasi PDF (berbagi batas serentak dengan aplikasi; berkas sementara Livewire dihapus begitu ditolak saat unggah atau selesai dibaca; unggahan yang ditinggal dicatat dan dihapus penjadwal tiap 5 menit setelah 15 menit, hanya berkas halaman ini), cek status siapa pun dengan NIK atau email (30 per jam per admin; alat admin, tidak terkena batas email dinas D-26), setiap cek tercatat di activity log `asn-portal-tte` event `tte_status_checked` (`causer` = admin, `identity_kind`, `masked_identity` dengan format samaran yang sama, NIK `************0001`, `result`); bila audit gagal ditulis, hasil tidak ditampilkan. Statistik 14 hari dari aplikasi (tabel `nawasara_kisara_app_tte_checks`: jenis, sumber, hasil, durasi; tanpa identitas; dihapus setelah 90 hari, penjadwal 04:10 WIB) dan indikator koneksi Esign Client (di-cache 5 menit).

Operasional: verifikasi bisa berjalan sampai 90 dtk. `request_terminate_timeout` php-fpm harus ≥ 120 dtk (nawasara-dev `docker/php-fpm.conf`, cabang `fix/T-85-fpm-timeout`; sebelumnya 60 dtk memutus permintaan sebelum BSrE menjawab); `fastcgi_read_timeout` nginx untuk PHP (API dan `/livewire/update`) sudah 120 dtk; kode memanggil `set_time_limit(120)`. PDF 10 MB = badan multipart ±10 MB (base64 ±14 MB hanya antara Nawasara dan Esign Client), masih di bawah `client_max_body_size 20M`.

#### Pengirim kabar (`KisaraAppNotifier`)

`send(sub, topic, title, body, data)` selalu menulis kotak, lalu mengirim FCM ke tiap HP aktif (`revoked_at` kosong, maks 10) bila sakelar jenis itu menyala (tanpa baris tersimpan, bawaan jenis berlaku). `sendData(sub, type, data)` mengirim pesan data tanpa tampilan dan tanpa baris kotak. Tidak pernah melempar galat ke pemanggil. Muatan push: `notification` hanya judul dan isi, `data` hanya `{type, id}` (teks; `type` = topik tanpa akhiran `:<alamat>`, `id` = `data.id` pengirim atau id baris kotak). Judul, isi, atau `id` yang memuat `@` atau 18 digit berturut-turut (bentuk alamat email dan NIP) diganti teks umum sebelum ke FCM dan dicatat `kisara_app.notification.personal_data_scrubbed` (NFR-S05), `android.notification.channel_id` dari `NotificationTopics::channelFor` (`security`, `email`, `services`, `announcements`). FCM lewat `FcmChannel` nawasara-notification (Vault grup `fcm`) di balik antarmuka `PushSender`; ganti pengikatan di container untuk memakai project Firebase lain. Belum dikonfigurasi: kotak tetap terisi, push dilewati, satu peringatan `kisara_app.push.skipped` per kumpulan. Token `UNREGISTERED` menghapus baris perangkat. Log per kumpulan: `kisara_app.push.started` dan `kisara_app.push.completed` (count, sent, failed per alasan, duration_ms), tanpa token dan tanpa isi pesan.

#### Kabar masuk dari perangkat baru (`NewLoginDetector`, FR-14, D-08 a)

Penjadwal tiap 30 detik (`nawasara-asn-portal:kisara-app-new-login`, tanpa tumpang tindih) membaca event `LOGIN` realm pegawai lewat admin API Keycloak (`/events?type=LOGIN&dateFrom=<ms>&direction=asc`, per halaman `KISARA_APP_NEW_LOGIN_PAGE_SIZE`, maks `KISARA_APP_NEW_LOGIN_MAX_PER_RUN` per putaran; sisanya putaran berikut). Butuh Keycloak yang menerima `dateFrom` dalam milidetik dan `direction` (Keycloak 24 ke atas) dan penyimpanan event `LOGIN` aktif di realm.

- Titik baca disimpan di cache (`kisara_app.new_login.read_point`, tanpa kedaluwarsa). Putaran pertama (atau cache dikosongkan) hanya menyetel titik baca ke "sekarang", tanpa memutar ulang riwayat. Titik baca maju hanya bila putaran berhasil; Keycloak tidak terjangkau dicatat `kisara_app.new_login.run.failed` dan event dibaca lagi di putaran berikut, jadi kabar terlambat tetapi tidak hilang.
- Kombinasi (`sub`, klien, jaringan) disimpan di `nawasara_kisara_app_known_logins`. Jaringan = prefiks /24 (IPv4) atau /48 (IPv6) yang di-HMAC-SHA256 dengan `KISARA_APP_NEW_LOGIN_SALT` (kosong = `APP_KEY`); IP mentah tidak disimpan. Semua akun realm dipelajari, termasuk yang belum memasang aplikasi.
- Kombinasi baru, atau yang tidak terlihat selama `KISARA_APP_NEW_LOGIN_WINDOW_DAYS` (90): bila akun punya HP aktif, kirim `security.new_login` "Akun Anda dipakai masuk" berisi nama aplikasi (katalog), perkiraan lokasi (`IpLocator`, tanpa IP) dan jam WIB; `data` = `{type: session, id: <sessionId>, session_id: <sessionId>}` agar aplikasi menyorot sesi itu. HP yang `keycloak_session_id`-nya sama dengan sesi yang masuk tidak dikirimi; bila hanya HP itu yang aktif, tidak ada kabar. Kombinasi yang sudah dikenal hanya memperbarui `last_seen_at`.
- Batas yang diketahui: masuk aplikasi Kisara sendiri dari jaringan baru bisa sampai ke HP itu bila detektor membaca event sebelum HP mendaftarkan sesi barunya (`POST /devices`).
- Log per putaran: `kisara_app.new_login.run.completed` (`read`, `new`, `notified`, `skipped_self`, `capped`, `duration_ms`), tanpa IP. Harian 03:55 WIB `KnownLoginCleanup` menghapus kombinasi yang tidak terlihat 90 hari, per 1000 baris (`kisara_app.known_logins.cleanup.*`).

Perangkat push: harian 04:00 WIB `DeviceCleanup` menghapus baris perangkat yang `last_seen_at`-nya lebih tua dari `KISARA_APP_DEVICE_STALE_DAYS` (35 hari, di atas batas idle luring aplikasi 30 hari), per 1000 baris; log `kisara_app.devices.cleanup.completed` hanya `removed`, `stale_days`, `duration_ms`. `/me` yang menjawab `not_eligible` (akun nonaktif atau bukan ASN) memanggil `KisaraAppRevoker::revokeAll(sub)`: semua HP akun itu dikirimi `session.revoked` lalu ditandai dicabut.

#### Persetujuan masuk lewat aplikasi (FR-27, D-16)

Untuk Keycloak (simashebat-authenticator), server ke server: prefiks `/api/v1/login-approval`, middleware `api.auth` + scope `asn-portal.login-approval` + `RequireLoginApprovalToken` (403 kecuali token punya IP allow-list yang tidak kosong dan scope itu satu-satunya scope-nya) + batas per token API `KISARA_APP_LOGIN_APPROVAL_RATE_PER_MINUTE` (bawaan 6000/menit). `api.log` hanya untuk POST dan DELETE; GET status (dipanggil tiap 2 detik) tidak ditulis ke log akses. Keputusan dan pembuatan permintaan berjalan di bawah kunci cache per akun (`login-approval:<sub>`), jadi POST bersamaan tidak bisa melewati batas kirim ulang atau jeda; kunci yang masih dipegang setelah 1 detik menjawab 204 (`skipped`, alasan `busy`). Tidak menerima token pengguna; `sub` dari Keycloak.

| Metode | Path | Isi |
|---|---|---|
| POST | `/challenges` | `{sub, client_id, ip, user_agent}` → 201 `{id, number}` (ULID, angka 10..99) bila ditawarkan; 204 bila tidak (OTP); 429 `{error:{code: paused\|resend_limit}}` + `Retry-After` (OTP); 422 `validation_failed` |
| GET | `/challenges/{id}` | 200 `{status: pending\|approved\|denied\|expired}`. `approved` hanya dijawab sekali; sesudahnya, juga untuk yang dibatalkan atau tidak dikenal: 404 `not_found` |
| DELETE | `/challenges/{id}` | 204 (permintaan `pending` → `cancelled`; persetujuan yang belum dibaca tidak bisa dibaca lagi); 404 bila tidak dikenal |

Ditawarkan bila: sakelar `login_approval` di halaman Aplikasi Kisara `all`, atau `pilot` dan NIP pemilik HP diizinkan Akses Layanan `kisara-app-login-approval`; bukan akun peninjau toko (HP dengan NIP pengganti peninjau); ada HP aktif dengan `app_version_code` ≥ `KISARA_APP_LOGIN_APPROVAL_MIN_VERSION_CODE` dan `has_screen_lock` true; akun tidak dijeda (3 penolakan dalam 1 jam → jeda 1 jam); maks 3 permintaan per 10 menit. Permintaan berumur 120 detik. Angka dan dua pengecoh dari `random_int`. Push `login.approval` (judul saja, `data` `{type, id}`, ke HP yang memenuhi syarat) lalu perkiraan kota dikerjakan **setelah** jawaban ke Keycloak (`defer`), push lebih dulu, jadi batas 2 detik Keycloak hanya menanggung beberapa kueri berindeks dan penyedia lokasi yang lambat tidak menunda push. Kota dari `LoginApprovalPlace`: jaringan yang dikenal (kantor, alamat privat) dinamai lokal; selain itu **IP dikirim ke penyedia geolokasi** (endpoint dan token `nawasara-secscan.geolocation`, batas waktu 1 detik), hasilnya di-cache 30 hari dengan kunci HMAC alamat (bukan alamat itu sendiri). IP tidak disimpan di tabel, tidak dicatat di log aplikasi (kegagalan hanya mencatat kelas galat atau status HTTP), dan tidak dipakai sebagai kunci cache.

Log: `login_approval.created`, `approved`, `denied` (`reason`), `expired`, `cancelled`, `consumed`, `throttled` (`reason`), `skipped` (`reason`: `switch_off`, `not_in_pilot`, `reviewer`, `no_device`, `unsupported_version`, `no_screen_lock`, `busy`), `token_refused`, `pause_started`, dengan `sub`, `client_id`, `request_id` (dari `X-Request-Id` Keycloak bila ada, juga dikembalikan di header). Harian 04:05 WIB `LoginApprovalCleanup` menandai yang lewat waktu sebagai `expired` dan menghapus baris lebih dari 30 hari, per 1000 baris; jumlah 30 hari di bagian Pemakaian dihitung dari tabel itu sendiri.

### Aplikasi Kisara Mobile tanpa login

Prefiks `/api/v1/kisara-app/public`, hanya batas per IP (`KISARA_APP_PUBLIC_RATE_PER_MINUTE`), tanpa `api.staff.identity`. Tidak ada data pribadi.

| Metode | Path | Isi |
|---|---|---|
| GET | `/config` | `{data:{min_version_code, recommended_version_code, support_url}}` dari env di atas |

### Kisara Mail antarserver (token `nws_`)

Prefiks `/mail-service`, middleware `api.auth` + scope per rute (**`asn-portal.mail.holdings`** untuk `/holdings` dan `/pgp-revoked`, **`asn-portal.mail.notify`** untuk `/notify` dan `/app-watch-list`; token khusus server Kisara Mail, IP diizinkan hanya LXC 143), 30/menit. Token dengan satu scope tidak dapat memakai rute scope lain (403).

| Metode | Path | Isi |
|---|---|---|
| POST | `/mail-service/holdings` | `{checks: [{sub, nip?, mailbox}]}` (maks 200) → `{data: [{sub, mailbox, held}]}` |
| POST | `/mail-service/pgp-revoked` | `{mailbox, sub, fingerprint?}` → 204; salinan kunci PGP seseorang yang tak lagi memegang mailbox dihapus Kisara Mail, dicatat atas `sub` orang itu agar pemegang lain tahu |
| POST | `/mail-service/notify` | `{mailbox, count}` (`mailbox` alamat email, `count` bilangan bulat 1 sampai 1000) → 202 `{data:{notified:n}}`; 404 `unknown_mailbox` bila tak ada pemegang maupun entri registry; 422 `validation_failed` |
| GET | `/mail-service/app-watch-list` | scope `asn-portal.mail.notify` (token sama dengan `/notify`) → `{data:{mailboxes:[alamat,...], generated_at}}`: mailbox **pribadi** (tertaut ke satu NIP di cPanel, bukan aset `email` registry) yang pemiliknya punya HP Kisara aktif dan sakelar `mail.new:<alamat>`-nya tidak mati. Mailbox bersama tidak pernah dimuat: Kisara Mail hanya masuk ke mailbox bersama bila sesi pemegangnya sudah membukanya (jejak pembukaan), dan pemakai aplikasi saja tak punya sesi itu. Hanya alamat: tanpa `sub`, NIP, atau nama. Di-cache 60 detik. Dipakai watcher agar ASN yang hanya memakai aplikasi tetap dapat kabar email baru; 503 `watch_list_unavailable` bila gagal dibaca |

`/notify` mengirim kabar `mail.new:<alamat>` (judul "Email baru", isi "N email baru di kotak surat Anda", data baris `{type:"mail"}`; push `{type:"mail.new", id:<id baris kotak>}`, tanpa alamat; alamat tetap terbaca dari jenis baris `mail.new:<alamat>` lewat API ber-token) ke tiap pemegang mailbox yang punya HP aktif; sakelar per mailbox milik pengguna tetap berlaku. Tanpa subjek, pengirim, atau id pesan. Pemegang dicari dari tautan cPanel (NIP lewat baris perangkat) dan penugasan PIC registry. Pasangan (pemegang, mailbox) yang sudah diberi kabar kurang dari 5 menit lalu **digabung**: tidak ada push atau baris kotak baru, dihitung di `coalesced` (jendela di cache lewat `Cache::add`, kunci berupa hash). `notified` hanya menghitung pemegang yang diberi kabar. Log `kisara_app.mail_notify` memuat domain mailbox saja (bukan alamat penuh), `holders`, `notified`, `coalesced`, `duration_ms`.

**Kabar VPN dan peringatan PIC (FR-15).** `VpnExpiryNotifier` berjalan harian 07.00 WIB (`nawasara-asn-portal:kisara-app-vpn-expiry`): akun VPN aktif yang sisa harinya tepat 14 atau 3 (hari kalender WIB, tanggal berakhir dikurangi hari ini) mendapat `vpn.expiring` ("VPN hampir berakhir", "VPN <nama> berakhir N hari lagi", data `{type:"vpn", id}`) ke pemiliknya (`users.keycloak_id`). Idempoten per (id VPN, ambang, tanggal berakhir) lewat penanda di cache (`Cache::add`, berlaku 20 hari); perpanjangan mengubah tanggal sehingga diperingatkan lagi. Dipilih cache, bukan tabel: pekerjaan berjalan sekali sehari dan satu ambang hanya cocok pada satu hari, jadi penanda yang hilang paling jauh mengulang satu kabar pada hari yang sama. Log `kisara_app.vpn_expiry.started` dan `.completed` (candidates, due, sent, skipped, duration_ms).

`PicAlertListener` mendengar event `AlertFired` dan `AlertResolved` dari nawasara/alerting untuk aturan `uptime.monitor.down` (target `UptimeMonitor`), mencocokkan host monitor dengan aset situs registry (`SiteDirectory::ASSET_TYPES`), dan mengirim `pic.alert` ("Layanan bermasalah" atau "Layanan pulih", isi: host situs, data `{type:"site", id:<host>}`) ke semua PIC aset itu. Naik-turun dalam 10 menit digabung (satu kabar per monitor dan arah, `Cache::add`). Server (Proxmox) belum punya event turun/naik di paket mana pun, jadi belum dicakup. Log `kisara_app.pic_alert.completed` / `.skipped` / `.failed`.

Menerbitkan token `/notify`: di panel Nawasara, menu token API, buat token `nws_` baru khusus server Kisara Mail dengan scope **`asn-portal.mail.notify`** saja (jangan digabung dengan `holdings`), IP diizinkan hanya LXC 143, lalu simpan nilainya di Vault server Kisara Mail. Scope muncul di daftar setelah paket ini dimuat (didaftarkan di `registerApiScopes`).

Dipakai *watcher* pemberitahuan Kisara Mail, yang berjalan saat tak ada yang masuk sehingga tak punya token pengguna. Hanya menjawab ya/tidak untuk pasangan yang ditanyakan — **tidak pernah** mendaftar siapa pemegang sebuah mailbox, jadi token ini tak dapat dipakai menelusuri direktori. `/notify` pun tidak mengembalikan pemegang, hanya jumlah yang diberi kabar.

### Reset MFA tanpa login (server portal)

Middleware: `api.auth` (token `nws_` server portal) → `scope:asn-portal.mfa.reset` → batas per IP asli. Server portal meneruskan IP pengguna di header `X-Portal-Client-IP`.

| Metode | Path | Isi |
|---|---|---|
| POST | `/public/mfa-reset/request` | `{nip}` → `{channel, destination ter-mask, ttl_minutes}`; 404 bila NIP tak terdaftar, 429 bila batas kirim habis |
| POST | `/public/mfa-reset/verify` | `{nip, code}` → semua autentikator dihapus, diaudit, dan diberitahukan ke email |

### Email dari SIMAS Hebat (server SIMAS Hebat)

Middleware: `api.auth` (token `nws_` khusus server SIMAS Hebat, IP allow-list wajib) → `scope:asn-portal.staff.email.write` → 30/menit.

| Metode | Path | Isi |
|---|---|---|
| PUT | `/staff/{nip}/email` | `{email}` → `{nip, updated}`; `updated:false` bila email sama. 404 `nip_not_found` bila NIP belum pernah login Kisara, 409 `email_in_use` bila email dipakai akun lain, 422 `invalid_nip`/`invalid_email`, 503 `identity_unavailable` |

Panduan untuk tim SIMAS Hebat: `docs/api-superapps/kisara-update-email.md` di repo app.

### Menu 9 titik Kisara (server Akun Kisara, Kisara Mail, Kisara Workspace)

Prefix **`/api/v1/kisara`** (bukan `/asn-portal`). Middleware: `api.auth` (token `nws_` milik server produk) → `scope:asn-portal.launcher.read` → `api.log` → 300/menit per IP.

| Metode | Path | Isi |
|---|---|---|
| GET | `/launcher?nip={18 digit}` | menu yang sudah disaring untuk ASN itu; 422 `invalid_nip`; `ETag` + `Cache-Control: private, max-age=300`, `If-None-Match` yang sama dijawab 304 |

```json
{
  "data": {
    "sections": [
      {"id": "workspace", "label": "Kisara Workspace"},
      {"id": "ecosystem", "label": "Ekosistem Kisara"}
    ],
    "items": [
      {"id": "kisara-docs", "label": "Docs", "name": "Kisara Docs",
       "url": "https://docs.ponorogo.go.id/docs", "icon": "docs", "icon_url": null,
       "abbreviation": null, "color": null, "section": "workspace", "order": 10}
    ],
    "all_apps": {"label": "Semua aplikasi", "url": "https://asn-account.ponorogo.go.id/apps"}
  }
}
```

`items` sudah terurut (bagian dulu, lalu `order`); produk cukup mengelompokkan per `section`. `icon` adalah **kunci**, bukan alamat: tiap produk memetakannya ke berkas ikonnya sendiri (`docs`, `sheets`, `slides`, `drive`, `kisara-mail`, `akun-kisara`, `portal-asn`, `nawasara`, `gasta`); `icon_url`/`abbreviation`/`color` hanya cadangan untuk kunci yang belum dikenal produk. `id` = slug katalog, stabil. Isi bawaan setelah `LauncherSeeder`: Docs, Sheets, Slides, Drive (audience `workspace`), Mail (audience `mail`), Akun | Portal ASN, Nawasara, Gasta.

`launcher_audience` = `all` atau **kunci layanan** Akses Layanan Kisara (`workspace`, `mail`, ...): item hanya tampil bagi yang boleh memakai layanan itu. Nilai lama `workspace-pilot` diganti `workspace` oleh migrasi `2026_11_19_100002`, dan tetap dibaca sebagai `workspace` bila masih ada. ⚠️ Migrasi tidak mengubah audience baris Mail yang sudah ada di produksi (tadinya `all`): ubah sendiri di Katalog Aplikasi bila ikon Mail hanya untuk peserta.

Menambah atau mengubah isi menu: panel **Katalog Aplikasi** → Ubah/Tambah → bagian "Menu 9 titik Kisara" (Bagian, Untuk, Label Menu, Kunci Ikon, Urutan Menu). Aplikasi yang hanya untuk menu dibuat dengan "Tampil di Portal ASN" dimatikan.

### Halaman Aplikasi Kisara (panel Nawasara)

`/nawasara-asn-portal/kisara-app`, izin `kisara-app.manage`. Mengatur `min_version_code`, `recommended_version_code`, dan `support_url` yang dibaca `/me` dan `/kisara-app/public/config`. Urutan nilai: tabel `nawasara_kisara_app_settings` dulu, lalu config/env (bawaan). Cache 60 detik, dibuang saat simpan. Simpan wajib beralasan (maks 200 karakter), versi disarankan tidak boleh di bawah minimum, tautan harus https, menaikkan minimum meminta sudo. Sakelar `attendance_teaser` (ubin Presensi segera hadir, FR-26) disimpan lewat formulir sendiri di tabel yang sama, bawaan mati, tanpa env, juga wajib beralasan; mematikannya tidak menghapus data minat. Tiap perubahan masuk activity log `kisara-app-settings` (siapa, lama menjadi baru, alasan). Bagian Pemakaian Aplikasi menampilkan angka gabungan saja (HP aktif dan dicabut, ASN aktif 30 hari, ASN berminat presensi sebagai angka total, kabar 7 hari per jenis dan porsi belum dibuka), cache 10 menit, tanpa daftar per ASN.

#### Pengumuman (FR-19)

Bagian **Pengumuman** di halaman yang sama (izin sama). Admin menulis judul (maks 60 karakter, tanpa `@` atau 18 digit karena ikut tampil di push) dan isi (maks 500), lalu memilih sasaran:

- **Semua ASN**: akun aktif cermin Keycloak (`nawasara_keycloak_users`, `enabled`) yang username-nya NIP 18 digit, sekitar 12 rb.
- **OPD tertentu**: akun di atas yang profil SIMAS-nya (`nawasara_registry_simas_profiles`, status `ok`) berada di OPD itu. Butuh paket Registry; tanpa Registry pilihan ini tidak muncul.
- **PIC layanan**: pengguna yang PIC (peran apa pun) dari aset Registry aktif, aturan sama dengan `is_pic` di `/me`. Butuh Registry.

Formulir menampilkan perkiraan jumlah penerima dan meminta centang "push yang sudah tampil tidak dapat ditarik". Kirim hanya mencatat baris `nawasara_kisara_app_announcements` (status `queued`) dan menaruh langkah pertama `SendAnnouncementJob` di antrean; tidak ada penulisan kotak di dalam request.

Pengiriman berjalan **satu kumpulan per eksekusi job**, karena antrean produksi mengambil ulang job setelah 90 detik (`retry_after`) walau job itu masih jalan. Tiap `SendAnnouncementJob` (batas 55 detik, 3 percobaan, jeda 10 dan 30 detik, unik per pengumuman dan kursor) membaca 1000 akun berikutnya sesudah kursornya, lalu di bawah kunci baris pengumuman memeriksa bahwa kursor tersimpan masih kursor job itu, menulis baris kotak (`type` `announcement`, `data.id` = id pengumuman, kolom `announcement_id`) dan memajukan kursor serta jumlah penerima dalam satu transaksi, kemudian menaruh job untuk kursor berikutnya. Eksekusi ganda atau yang diambil ulang untuk kursor yang sama tidak menulis baris apa pun; ia hanya memastikan langkah untuk kursor sekarang ada (dibuang kunci unik bila langkah itu sudah antre atau berjalan, sekaligus menyambung rantai yang terputus karena worker mati). Kunci unik job butuh penyimpanan cache bersama (Redis atau database), seperti semua `ShouldBeUnique`. Halaman kosong menandai selesai: status `sent`. Push dikirim terpisah oleh `PushAnnouncementJob` per 10 akun (batas 55 detik, **tidak pernah diulang**) ke HP aktif yang sakelar `announcement`-nya menyala (kanal Android `announcements`); pengumuman yang sudah ditarik tidak di-push lagi. Push hanya membawa judul dan teks tetap "Pengumuman baru dari Diskominfo. Buka aplikasi Kisara untuk membacanya."; isi yang diketik admin tidak pernah lewat FCM dan dibaca dari `/notifications`. Log: `kisara_app.announcement.send.started` (sekali, saat `queued` menjadi `sending`), `.completed` (sekali, `count` total dan `duration_ms` sejak mulai), `.failed` (`cursor`, `count`, `error`) per eksekusi yang gagal, `.step_skipped` untuk eksekusi ganda, `.given_up` setelah 3 percobaan, plus `kisara_app.push.*` per job push. Setelah semua percobaan habis status menjadi `failed` (kotak yang sudah terisi tetap; belum ada tombol kirim ulang, yang tersedia Tarik). Push paling banyak sekali: job push dibuat sesudah kumpulan tersimpan, jadi worker yang mati di antara keduanya meninggalkan kumpulan itu di kotak tanpa push, dan job push yang melewati 55 detik (FCM sangat lambat) menghentikan sisa push-nya (`kisara_app.announcement.push.failed`). Tidak ada syarat khusus pada konfigurasi antrean.

**Tarik** (menu baris) wajib beralasan (maks 200) dan meminta sudo. Status menjadi `withdrawn` di bawah kunci baris, jadi kumpulan yang sedang dikirim berhenti; `WithdrawAnnouncementJob` menghapus 1000 baris kotak per eksekusi (batas 55 detik, unik per langkah) lalu menaruh langkah berikutnya selama kumpulannya penuh (`kisara_app.announcement.withdraw.started/completed/failed`, `removed` total dan `duration_ms` di langkah terakhir; setelah 3 percobaan gagal `kisara_app.announcement.withdraw.given_up` dengan `rows_left`). Push yang sudah tampil di HP tidak dapat ditarik, dan formulir serta jendela tarik menyebutkannya.

Audit: activity log `kisara-app-announcements`, penyebab = admin. Peristiwa `queued` (siapa, sasaran, OPD), `completed` dan `failed` (jumlah penerima), `withdrawn` (siapa, sasaran, jumlah, alasan). Isi pengumuman tidak masuk audit; ia tetap di baris pengumuman.

### Akses Layanan Kisara (server layanan Kisara: Kisara Mail)

Prefix `/api/v1/kisara`. Middleware: `api.auth` (token `nws_` milik server layanan) → `scope:asn-portal.access.read` → `api.log` → 600/menit per IP (`ASN_PORTAL_ACCESS_RATE_PER_MINUTE`). Scope sendiri, terpisah dari menu 9 titik: token menu tidak bisa bertanya soal akses, dan sebaliknya.

| Metode | Path | Isi |
|---|---|---|
| GET | `/access/{nip}?app=mail` | `{nip, app, allowed, reason, stage}`. Selalu 200 untuk layanan yang dikenal, termasuk penolakan. 422 `unknown_app` bila `app` kosong atau tidak ada di `config('nawasara-asn-portal.access.apps')` |

```json
{"data": {"nip": "199001012020121001", "app": "mail", "allowed": false, "reason": "not_participant", "stage": null}}
```

`reason` (urutan pemeriksaan, sama dengan `AccessDecider` Workspace): `invalid_nip` (bukan 18 digit; login admin pun dijawab 200, bukan 404) → `kill_switch` → `account_disabled` (akun Kisara nonaktif di snapshot Keycloak) → terbuka untuk semua (`allowed`, `stage` 3) → `not_participant` / `revoked` (ada baris, tapi dinonaktifkan). Tanpa nama, email, atau OPD: daftar-izin di `KisaraAccessResource`.

Kisara Workspace tidak memanggil endpoint ini: Workspace Web tetap bertanya `/api/v1/workspace/access/{nip}`, dan `nawasara/workspace` sendiri bertanya `KisaraAccess` di dalam proses (lihat README-nya).

### Publik (tanpa login)

Batas per IP.

| Metode | Path | Isi |
|---|---|---|
| GET | `/public/apps` | katalog aplikasi aktif yang `show_in_portal` |
| GET | `/public/icons/{file}` | ikon aplikasi yang diunggah (tanpa throttle, cache setahun) |
| GET | `/public/help?kind=faq\|sign_in_help` | bantuan, jawaban Markdown |
| GET | `/public/legal/{privacy\|terms}` | versi berlaku + `upcoming` bila sudah diumumkan; 404 `not_published` bila belum ada |

## Keputusan yang jangan dibatalkan

### "Keluar dari semua perangkat lain" juga mengakhiri sesi 30 hari

Sejak 27 November 2026 Akun Kisara, Portal ASN, Kisara Mail, Workspace, dan
Kisara PDF memakai token `offline_access` (sesi 30 hari). Sesi offline **tidak
muncul** di daftar sesi biasa Keycloak dan **tidak ikut berakhir** saat sesi
online-nya dihapus. Karena itu daftar perangkat menggabungkan sesi online dan
offline (`KeycloakDirectory::sessions`, per klien di
`keycloak.offline_session_clients`), dan mengakhiri sesi menghapus kedua bagiannya.

- **Aplikasi baru yang memakai sesi 30 hari wajib ditambahkan** ke
  `ASN_PORTAL_OFFLINE_CLIENTS`. Kalau tidak, laptop yang hilang tetap masuk ke
  aplikasi itu meski pegawai sudah menekan tombolnya. Bawaan sudah memuat
  `kisara-android`; bila env ini diisi di produksi, tambahkan juga di sana.
- **Gagal berarti gagal.** Bila Keycloak tidak menjawab, halaman menjawab 503,
  bukan "0 perangkat". Sebuah sesi dihitung dikeluarkan hanya bila bagian online
  DAN offline-nya terhapus (404 = sudah tidak ada). Sebagian gagal dilaporkan
  "N sesi dikeluarkan, M belum berhasil".
- **uuid klien di-cache sehari hanya bila semua ditemukan**; hasil sebagian 10
  menit, kegagalan tidak di-cache. Klien yang dibuat ulang (uuid baru, 404) dicari
  ulang otomatis.
- Aplikasi lain di peramban yang **sama** berbagi id sesi SSO dengan Akun Kisara,
  jadi ikut tetap masuk. Yang dikeluarkan adalah sesi lain, bukan perangkat lain;
  satu perangkat dapat memegang beberapa sesi.
- Aplikasi yang dikeluarkan masih dapat bekerja sampai access token-nya habis
  (sekitar 5 menit), kecuali ia menangani backchannel logout.

**Menu 9 titik memakai katalog yang sama dengan kolom sendiri, bukan tabel kedua dan bukan memangkas katalog** (ADR 0006 di `docs/plan/kisara-workspace`). Katalog adalah daftar aplikasi SSO yang ditampilkan Portal ASN; memangkasnya agar cocok dengan menu akan mengosongkan Portal ASN, dan tabel kedua berarti dua katalog untuk hal yang sama. Maka `launcher_section`/`launcher_sort`/`launcher_audience`/`launcher_label`/`launcher_icon` terpisah dari `sort_order`, dan `show_in_portal` (bawaan `true`, sehingga semua baris lama tetap di tempatnya) membuat Docs atau Drive bisa ada di menu tanpa muncul sebagai kartu di Portal ASN. `LauncherSeeder` sengaja tidak dijalankan migrasi: memasang paket tidak mengubah apa pun sampai seseorang memutuskan menyalakan menu, dan baris yang sudah ada (slug sama, atau URL sama) hanya diisi kolom menunya, sekali, tanpa menimpa suntingan admin.

**Item berakses ditentukan `KisaraAccess`, dan tertutup bila ragu.** Aturan yang sama dipakai pintu setiap layanan (API akses Kisara Mail, API akses dan grup Keycloak `workspace-pilot` milik Workspace), jadi menu tidak pernah menawarkan Docs kepada orang yang pintunya lalu menolak; kill switch pun menyembunyikannya. Bila pemeriksaan melempar galat, item itu disembunyikan. Ikon Docs yang hilang hanya kurang nyaman; ikon yang membawa setiap ASN ke halaman "sedang uji coba" adalah bug yang terlihat. Nilai `launcher_audience` yang tak dikenal juga tidak ditampilkan.

**Akses Layanan Kisara tinggal di paket ini, bukan di `nawasara/workspace`.** Paket ini sudah memegang katalog aplikasi Kisara dan menu 9 titik, jadi layanan berikutnya cukup satu entri di `config('nawasara-asn-portal.access.apps')`, tanpa bergantung pada Workspace. Arah ketergantungannya dibalik dari sebelumnya: kini `nawasara/workspace` yang mencari `KisaraAccess` lewat nama kelas (bukan dependensi composer), dan mendengarkan event `KisaraAccessChanged` untuk menyamakan grup Keycloak-nya.

**Satu baris per (NIP, layanan), unik untuk SEMUA baris, bukan hanya yang aktif.** MySQL tidak punya indeks unik bersyarat. "Nonaktifkan" mengisi `removed_at` pada baris yang sama, "Aktifkan" mengosongkannya; riwayat siapa melakukan apa ada di log aktivitas (`kisara-access`). "Hapus" (dengan sudo) hanya untuk salah input dan menghapus semua baris orang itu.

**Daftar pilot Workspace disalin di dalam migrasi yang membuat tabelnya, bukan langkah manual.** Workspace beralih ke tabel ini begitu tabelnya ada; langkah terpisah berarti semua peserta terkunci dari Workspace di antara `migrate` dan langkah itu. Yang disalin: baris AKTIF saja, masing-masing ke `workspace` DAN `mail` (keputusan pemilik: semua peserta Workspace juga mencoba Mail), dengan tahap, catatan, `added_by`, id Keycloak, dan tanggal ditambahkan; OPD override hanya untuk `workspace`; kill switch dan `pilot_open` Workspace menjadi pengaturan layanan `workspace`. Baris yang sudah ada tidak pernah ditimpa, jadi `KisaraAccessImportSeeder` aman diulang.

**`opd_id` tanpa foreign key.** Paket ini tidak bergantung pada `nawasara/registry`. Kolomnya hanya diisi untuk layanan yang konfigurasinya `opd_override => true` (Workspace: Folder OPD bila SIMAS keliru), dan pilihan OPD di formulir dibaca dari tabel registry bila ada.

**Kill switch dan "buka untuk semua" di-cache 30 detik**, pemanggil menyimpan jawaban 60 detik: perubahan sampai ke semua pintu dalam sekitar 90 detik. Menyalakan kill switch dan menutup kembali "buka untuk semua" butuh sudo, karena keduanya mencabut akses banyak orang sekaligus; arah sebaliknya tidak.

**Jawaban menu hanya punya dua varian, dan dibuat ramah cache.** Isinya tergantung katalog dan satu bit (peserta atau bukan), tidak memuat apa pun tentang orangnya. Katalog di-cache 5 menit di Nawasara dan dibersihkan setiap kali baris katalog disimpan atau dihapus; `ETag` adalah hash isi, sehingga produk yang mengirim `If-None-Match` mendapat 304. Produk tetap wajib menyimpan salinan terakhir yang berhasil (FR-03 AC-4): Nawasara mati tidak boleh menghilangkan menu.

**`icon` dikirim sebagai kunci, bukan URL.** Ketiga produk sudah membawa ikon merek Kisara sebagai berkas lokal (`/icons/eco/*.svg`) dengan ukuran yang disamakan; mengirim URL gambar dari panel akan membuat menu bergantung pada domain Nawasara untuk setiap gambar dan mengizinkan ikon yang ukurannya tak seragam.

**Email akun Kisara didorong SIMAS Hebat, tidak hanya ditarik saat login.** Authenticator Keycloak mengambil email dari jawaban `/auth/` SIMAS Hebat, jadi email hanya berubah saat login *berhasil*. ASN yang tidak bisa login (HP autentikator hilang) lalu meminta reset menerima tautannya di alamat LAMA. `PUT /staff/{nip}/email` dipanggil SIMAS Hebat saat email diubah di sana. Tiga hal sengaja: (1) email yang sudah dipakai akun lain **tidak dipindahkan** (409); realm melarang email ganda, dan memindahkannya berarti menyerahkan tautan reset akun itu ke orang lain; (2) alamat LAMA diberi tahu, karena mengganti email berarti mengganti ke mana tautan reset dikirim, dan pemilik harus tahu bila bukan dia yang mengubahnya; (3) NIP yang belum punya akun Kisara dijawab 404, **bukan dibuatkan akun**: login pertama sudah membuatnya dengan email terbaru.

**Kesehatan Kisara Mail ditarik, bukan dikirim.** Tiap 5 menit `KisaraMailHealth` membaca `KISARA_MAIL_METRICS_URL` (prod: `http://10.1.1.35:8080/internal/metrics`) lalu `Alerter::fire` `kisara-mail.imap-failing` (critical) bila > 5 % login IMAP gagal dari minimal 10 percobaan, dan `kisara-mail.unreachable` (warning) bila penghitungnya tak terbaca. Ditarik supaya Kisara Mail tidak butuh kredensial Nawasara untuk melapor; endpoint itu hanya terjangkau dari dalam (port 8080 hanya untuk LXC 140, lewat Cloudflare dijawab 404). URL kosong = mati, sehingga lingkungan dev tak membunyikan alarm tentang server yang tak dapat dijangkaunya. Di bawah 10 percobaan tidak ada putusan: 1 gagal dari 3 = 33 % dan tidak berarti apa-apa.

**Pembukaan mailbox dicatat dari dua jalur dan disimpan 1 tahun.** `webmail_opened` (Roundcube lewat Akun Kisara) dan `mailbox_opened` (Kisara Mail) sama-sama muncul di riwayat akses mailbox bersama (`via`), dihapus otomatis setelah 365 hari oleh jadwal `prune-mailbox-opens` 03.40 WIB. Jejak lain portal tidak ikut dipangkas. `opened` sengaja *gagal* bila jejak tak tertulis (beda dengan `record()` biasa yang menelan galat): pembukaan mailbox bersama tanpa jejak adalah persis yang dicegah riwayat akses.

**Kejadian kunci PGP ikut riwayat akses, bukan hitungan pemakaian.** `mailbox_pgp_event` masuk `MAILBOX_ACCESS_EVENTS` (riwayat + retensi 1 tahun) tetapi **tidak** `MAILBOX_OPEN_EVENTS`, karena `MailUsage` menghitung kunjungan dan mengambil kunci bukan kunjungan. Kunci privat dibuka di browser pemakai dan tidak pernah terlihat server mana pun, jadi yang dicatat adalah `pgp.copy_fetched` (Kisara Mail menyerahkan salinan terkunci), dan labelnya jujur: "mengambil kunci PGP", bukan "membuka".

**Kisara Mail punya grup rute sendiri (`/mail/*`), bukan ikut `/account/*`.** Rute akun dapat mengeluarkan sesi, mengunduh konfigurasi VPN, dan mengganti sandi; menambahkan client Kisara Mail ke `api.client` akun akan memberinya semua itu. Grup `/mail/*` hanya berisi yang dibutuhkan webmail, responsnya daftar-izin (tanpa `instance` WHM dan tanpa PIC lain), dan daftar mailbox-nya memakai `MailboxDirectory` yang sama supaya kedua aplikasi selalu sepakat siapa boleh membuka apa.

**`/account/servers` hanya membaca, tanpa tautan console.** Data diambil dari snapshot proxmox (diperbarui beberapa menit sekali), bukan dari API Proxmox saat halaman dibuka. Kolomnya daftar-izin di `ServerDirectory`: tanpa id internal, tanpa kredensial, tanpa console. Membuka console tetap aksi panel yang punya izin dan jejak auditnya sendiri. `disk_percent` sengaja `null` untuk VM QEMU, karena tanpa guest agent Proxmox melaporkan 0, dan 0% akan tampak seperti disk kosong.

**Akun memakai `api.staff.identity`, bukan `api.staff`.** `api.staff` menuntut baris `users` dan menolak sisanya dengan 403. Portal melayani *seluruh* ASN, dan sebagian besar tidak pernah membuka panel Nawasara. Identitas diambil dari `sub` token, tidak pernah dari parameter, dan `Auth::setUser()` sengaja tidak dipanggil supaya endpoint akun tidak mewarisi permission panel.

**`api.client` hanya mencocokkan `azp`.** Realm pegawai punya audience mapper yang menaruh nama client lain di `aud` token aplikasi lain. Kalau `aud` ikut dihitung, token aplikasi mana pun yang memuat nama portal di `aud` akan lolos ke endpoint akun. `ASN_PORTAL_KC_CLIENT` yang kosong menolak semua permintaan akun: portal yang belum dikonfigurasi harus tertutup, bukan terbuka.

**Portal yang menyusun permintaan authorize, Nawasara yang menentukan isinya.** Portal adalah client OIDC confidential: hanya ia yang memegang `state` dan verifier PKCE permintaannya, jadi URL Keycloak tidak bisa dibuat di sini. Yang diputuskan Nawasara adalah *aksi apa* yang boleh dimulai dan *kapan* harus masuk ulang. Nama `kc_action` dan aturan kesegaran ada di `AccountActions`, sehingga mengubahnya cukup rilis Nawasara, bukan rilis portal. Login yang lebih tua dari `ASN_PORTAL_RECENT_AUTH_SECONDS` (bawaan 300) mendapat `max_age=0` di permintaan yang sama, jadi pengguna masuk ulang lalu langsung masuk ke aksinya dalam satu redirect.

**Konten disimpan sebagai Markdown, bukan HTML.** Portal lama menyimpan jawaban FAQ dengan `<br>` dan `<a>` mentah lalu merendernya tanpa escape. Konten yang lewat API tidak boleh berupa markup yang harus dipercaya frontend; portal merender Markdown dengan HTML dimatikan.

**Dokumen hukum yang sudah terbit tidak bisa diubah atau dihapus.** Perubahan = versi baru. Dokumennya menjanjikan perubahan diumumkan 14 hari sebelum berlaku, dan apa yang disetujui pengguna pada tanggal tertentu harus tetap bisa dibaca. Versi dengan `effective_at` di masa depan tampil sebagai `upcoming`; versi terbit tanpa tanggal tidak pernah dianggap berlaku. `client_id` Keycloak tidak ikut di direktori publik.

**Versi pengganti dokumen hukum paling cepat berlaku 14 hari setelah terbit.** Dokumennya sendiri menjanjikan pemberitahuan 14 hari; versi pertama boleh langsung berlaku karena belum ada yang perlu diberi tahu. Menerbitkan butuh izin `asn-portal.legal.publish` dan sudo. Tanggal diisi dalam WIB dan disimpan UTC.

**Nama indeks dokumen hukum ditulis eksplisit.** Nama otomatis Laravel untuk tabel ini melebihi batas 64 karakter MySQL, dan migrasinya gagal di tengah dengan tabel yang sudah terbuat.

**Batas laju per `sub`, bukan per IP.** Satu kantor OPD keluar lewat satu IP publik; batas per IP akan membuat satu kantor yang sibuk mengunci stafnya sendiri.

**Kode sekali pakai: HMAC, batas percobaan, terikat NIP dan IP asli.** Dua kelemahan portal lama sengaja tidak ikut dipindah: verifikasi kodenya tanpa batas percobaan (kode 6 digit yang berlaku 60 menit bisa ditebak habis), dan saat kode salah, kode yang benar ditulis ke log. Di sini kode disimpan sebagai HMAC dengan `APP_KEY`, hangus setelah 5 tebakan salah, dan batas kirimnya dihitung per NIP *dan* IP asli dari `X-Portal-Client-IP`. Memakai `request()->ip()` akan membuat semua orang berbagi satu batas, karena semua permintaan datang dari IP server portal (rencana §4b). Email kodenya dikirim dengan `->sensitive()`, jadi kodenya tidak tersimpan di log notifikasi.

**Autentikator terakhir tidak bisa dihapus.** Verifikasi dua langkah wajib untuk akun ASN, jadi menghapusnya akan mengunci pemilik akun pada masuk berikutnya. Pengguna harus menambah autentikator lain dulu, atau memakai "Ganti perangkat" (`kc_action=CONFIGURE_TOTP`).

**Atribut Keycloak ditulis dengan representasi pengguna utuh.** `KeycloakClient::setUserAttribute()` hanya mengirim `attributes`; dengan declarative user profile Keycloak 26, PUT parsial bisa mengosongkan atau gagal pada field profil lain. `KeycloakDirectory::setAttributes()` mengambil pengguna, menggabungkan atribut, lalu mengirim semuanya, seperti portal lama yang sudah terbukti di produksi.

**`whatsapp_verified_at` hanya ditulis bila nomornya dibuktikan dengan kode.** Portal lama menulisnya setiap kali menyimpan, sehingga nomor yang tidak pernah diverifikasi tampak terverifikasi.

**Verifikasi nomor WhatsApp mati secara bawaan** (`ASN_PORTAL_WA_VERIFICATION=false`), sama dengan produksi sejak nomor WAGO diblokir. Menyalakannya diam-diam saat migrasi akan merusak alur selama gateway belum pulih. Ubah nomor tetap butuh login segar, karena nomor ini dipakai untuk reset MFA.

**Reset MFA hanya bisa dipanggil server portal.** Endpoint ini menulis identitas atas permintaan orang anonim. Penjaganya berlapis: token `nws_` khusus dengan daftar IP, NIP yang di-resolve di dalam Nawasara (endpoint tidak pernah menerima user id), kode yang terikat NIP, audit, dan email pemberitahuan ke pemilik akun. NIP yang tidak terdaftar dijawab 404, sama seperti portal lama; kalau perilaku ini mau diubah, ingat bahwa ASN butuh tahu ke mana kodenya dikirim.

**Kotak email diambil dari tautan NIP di WHM Ryder, bukan dari email akun.** Tim email menautkan tiap kotak ke identitas Kisara (subject = NIP) lewat External Authentication cPanel; `nawasara/whm` menyalinnya tiap 30 menit ke `nawasara_whm_mailbox_links`. Per 30 Oktober 2026: 907 tautan, 891 NIP, 890 kotak. Email akun Keycloak tidak dipakai karena bagi banyak ASN itu Gmail pribadi; mencocokkannya akan menyerahkan kotak ke orang yang salah. Penugasan PIC aset `email` di registry ditambahkan di atasnya, untuk kotak bersama yang belum ditautkan.

**Tertaut ke satu NIP = pribadi, ke beberapa NIP = bersama.** Hanya kotak pribadi yang kata sandinya bisa diganti dari portal. Kotak bersama dibuka tanpa kata sandi: kata sandi yang dibagikan tidak pernah bisa ditarik kembali, sedangkan tautan bisa dicabut, dan akses berakhir paling lama 30 menit setelahnya. Setiap pembukaan tercatat di `nawasara_webmail_sessions` dan terlihat oleh pemegang lain di `/access`. Nama pemegang diambil dari `preferred_username` cPanel (`NIP - Nama`) dengan NIP-nya dibuang.

**Alamat dari URL tidak pernah dipakai langsung.** Setiap aksi email mencari alamatnya di antara kotak milik pemanggil (`MailboxDirectory::find`); alamat lain dijawab 404, bukan 403, supaya keberadaan kotak orang lain tidak bisa ditebak.

**Penerusan hanya ke domain `ponorogo.go.id`.** Penerusan ke Gmail pribadi tidak terlihat PIC lain dan terus menyalin surat dinas setelah pemiliknya pindah tugas, yaitu persis akses yang ingin diakhiri desain tanpa kata sandi tadi. Subdomain diterima; akhiran palsu (`evilponorogo.go.id`) tidak.

**Konfigurasi VPN hanya dengan login segar, diaudit, dan diberitahukan.** Isinya kunci privat. Nawasara tidak membuat gambar QR terpisah: portal merender QR dari teks yang sama, supaya kuncinya hanya keluar sekali per unduhan. Akun yang kedaluwarsa dijawab 409; perpanjangan tetap diputuskan admin (`renew_requested_at` tampil di halaman VPN panel), karena kebijakan otomatisnya belum diputuskan.

**Situs dicocokkan lewat host yang dinormalkan, bukan tabel penghubung.** Uptime (Kuma), WHM, dan secscan tidak saling merujuk. `SiteHost` menyamakan `https://www.x.ponorogo.go.id/login` dan `x.ponorogo.go.id`; IP dan nilai yang bukan host tidak pernah dicocokkan. Temuan keamanan hanya dikirim sebagai jumlah: buktinya (kata kunci judi, isi halaman, nama database) tetap di panel.

**Kode cadangan mati sampai realm bisa memakainya** (`ASN_PORTAL_BACKUP_CODES=false`). Per 30 Oktober 2026 required action `CONFIGURE_RECOVERY_AUTHN_CODES` belum terdaftar di realm `asn-productions`, dan alur login `Simashebat` mewajibkan OTP Form tanpa langkah untuk kode cadangan. Kode yang bisa dibuat tetapi tidak pernah diterima saat masuk lebih berbahaya daripada tidak ada: orang mengandalkannya saat ponsel hilang. Menyalakannya butuh dua perubahan di Keycloak lebih dulu: daftarkan required action-nya, dan jadikan OTP Form serta Recovery Authentication Code Form pilihan (ALTERNATIVE) di sub-alur OTP. Uji di Keycloak dev, termasuk tampilan tema `asn-v2`.

**Email Akun Kisara dikirim dari Vault grup `smtp-kisara`, bukan `smtp`.** Isinya `kisara@ponorogo.go.id` di server email dinas Ryder, alamat yang sejak awal dipakai portal ASN lama. Grup `smtp` milik panel (per 3 November 2026 masih sebuah Gmail) tidak cocok untuk kode reset yang diterima ASN: alamat pengirim yang asing membuat orang ragu, dan kode yang diragukan tidak dipakai. Selama `smtp-kisara` belum lengkap, email tetap keluar lewat `smtp` (lihat `EmailChannel::resolveGroup` di `nawasara/notification`).

**Ikon aplikasi diunggah ke disk `public`, bukan SVG.** Berkasnya disajikan dari domain panel sendiri; SVG dapat memuat skrip, dan membuka berkas itu langsung akan menjalankannya di origin Nawasara. Hanya PNG, JPG, dan WebP, maks 512 KB, 64–1024 piksel per sisi. Nama berkas diberi akhiran acak, sehingga ikon yang diganti mendapat alamat baru: portal lama menyimpan katalog di cache 5 menit, dan alamat yang sama akan membuatnya terus menampilkan gambar lama. `icon_url` selalu absolut karena portal memuatnya dari domain lain. Berkas hanya dihapus bila alamatnya menunjuk ke rute ikon di host panel ini (`Table::storedIconPath`); alamat yang ditempel staf dari tempat lain tidak pernah disentuh.

**Ikon disajikan lewat rute `GET /api/v1/asn-portal/public/icons/{file}`, bukan `/storage`.** Di produksi `public/storage` adalah volume kosong tersendiri, sehingga `storage:link` tidak pernah berhasil dan setiap URL `/storage/...` menjawab 404 (diperiksa 4 November 2026). Rute ini sengaja di luar throttle endpoint publik: satu kantor OPD keluar lewat satu IP, dan tiap pemuatan halaman portal menarik semua ikon sekaligus. Nama berkas tidak pernah berubah isinya, jadi dijawab dengan cache setahun. ⚠️ nginx app memakai blok aset statis `\.(png|jpe?g|webp…)$` yang menelan URL ini sebelum sampai ke PHP; `docker/nginx.conf` di app-dev punya blok `^~` khusus untuk path ini. Mengubah prefiks rute berarti mengubah blok itu juga.

**Peringatan keamanan dikirim ke email akun, dan kegagalannya tidak menggagalkan aksi.** Perubahan sudah terjadi di Keycloak saat email dikirim; membatalkannya karena SMTP bermasalah justru membingungkan.

## Permissions

| Permission | Untuk |
|---|---|
| `asn-portal.content.view` | melihat konten portal di panel |
| `asn-portal.content.manage` | mengubah katalog, bantuan, dan draf dokumen hukum |
| `asn-portal.legal.publish` | menerbitkan dokumen hukum (mengikat semua ASN, tidak bisa diubah sesudahnya) |

| `asn-portal.access.view` | halaman **Akses Layanan Kisara** (`/nawasara-asn-portal/access`) |
| `asn-portal.access.manage` | menambah, mengubah, menonaktifkan, menghapus (sudo) akses; kill switch (sudo) dan "buka untuk semua" per layanan |
| `asn-portal.tte.check` | halaman **Cek TTE** (`/nawasara-asn-portal/tte`): verifikasi PDF dan cek status akun TTE siapa pun dengan NIK atau email (tercatat di audit). Jalankan ulang `PermissionSeeder` setelah deploy |
| `kisara-app.manage` | halaman **Aplikasi Kisara** (`/nawasara-asn-portal/kisara-app`): versi minimum dan disarankan, tautan bantuan, pengumuman (kirim dan tarik), ringkasan pemakaian aplikasi. Jalankan ulang `PermissionSeeder` setelah deploy |

- `asn-portal.usage.view`: halaman **Pemakaian Email** (`/nawasara-asn-portal/usage`): pembukaan mailbox per minggu per jalur (Roundcube lewat Akun Kisara vs Kisara Mail) dan ASN unik, untuk memutuskan kapan Kisara Mail dapat menggantikan Roundcube (FR-25 Kisara Mail).

## Roadmap

- Jumlah situs mati per minggu: butuh riwayat heartbeat Kuma, belum disimpan.
- "Kosongkan ruang" email (lampiran besar, sampah): butuh akses isi kotak lewat doveadm.
- Tiket RAKACA: platform terpisah, menyusul.

---

**Author:** Pringgo J. Saputro · **License:** MIT
