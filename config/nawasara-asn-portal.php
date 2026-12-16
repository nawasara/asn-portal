<?php

return [

    /*
    | The Keycloak client of the ASN account portal (realm asn-productions).
    |
    | Account routes accept ONLY tokens whose `azp` is this client
    | (api.client middleware). Empty = every account request is rejected:
    | an unconfigured portal must stay closed, not open to every application
    | in the employee realm.
    |
    | One id or a comma list (e.g. `asn-portal-production,kisara-android`),
    | so the Kisara mobile app can call the same account endpoints.
    |
    | The same client must also be listed in NAWASARA_STAFF_KC_CLIENTS,
    | otherwise the token is rejected one step earlier by the verifier.
    */
    'client_id' => env('ASN_PORTAL_KC_CLIENT', ''),

    /*
    | The Keycloak client of Kisara Mail (patra.ponorogo.go.id). Mail routes
    | (/asn-portal/mail/*) accept ONLY tokens whose `azp` is this client;
    | empty = every mail request is rejected. Must also be listed in
    | NAWASARA_STAFF_KC_CLIENTS.
    */
    'mail_client_id' => env('ASN_PORTAL_MAIL_KC_CLIENT', ''),
    'mail_rate_limit_per_minute' => (int) env('ASN_PORTAL_MAIL_RATE_PER_MINUTE', 120),

    /*
    | Kisara mobile app (Keycloak client `kisara-android`). Routes
    | /kisara-app/* accept ONLY tokens whose `azp` is this client; empty =
    | every request is rejected. Must also be listed in
    | NAWASARA_STAFF_KC_CLIENTS.
    */
    'kisara_app' => [
        'client_id' => env('KISARA_APP_KC_CLIENT', ''),
        // Per sub (NFR-S02).
        'rate_limit_per_minute' => (int) env('KISARA_APP_RATE_PER_MINUTE', 60),
        // Minimum version (app blocked by the update screen) and recommended
        // version (update card), as Android version codes. 0 = no limit.
        // Read by /me and GET /kisara-app/public/config.
        'min_version_code' => (int) env('KISARA_APP_MIN_VERSION_CODE', 0),
        'recommended_version_code' => (int) env('KISARA_APP_RECOMMENDED_VERSION_CODE', 0),
        'support_url' => env('KISARA_APP_SUPPORT_URL', 'https://rakaca.ponorogo.go.id'),
        // Per-IP limit for GET /kisara-app/public/config (no token).
        'public_rate_limit_per_minute' => (int) env('KISARA_APP_PUBLIC_RATE_PER_MINUTE', 60),
        // ASN directory (FR-28): per-account limit on /directory and
        // /directory/{id} (NFR-S14), on top of rate_limit_per_minute.
        'directory' => [
            'rate_limit_per_minute' => (int) env('KISARA_APP_DIRECTORY_RATE_PER_MINUTE', 30),
        ],
        // Cek TTE (FR-36, FR-37): per-account limits on POST /tte/verify and
        // POST /tte/status, on top of rate_limit_per_minute, and the largest
        // PDF accepted. Each call reaches the BSrE Esign Client (Vault `esign`).
        'tte' => [
            'max_upload_mb' => (int) env('KISARA_APP_TTE_MAX_UPLOAD_MB', 10),
            'verify_per_hour' => (int) env('KISARA_APP_TTE_VERIFY_PER_HOUR', 10),
            'status_per_hour' => (int) env('KISARA_APP_TTE_STATUS_PER_HOUR', 10),
            // POST /tte/reminder (FR-37b): every attempt counts, mismatches included.
            'reminder_per_hour' => (int) env('KISARA_APP_TTE_REMINDER_PER_HOUR', 5),
            // D-25: record the ASN's own certificate end date from documents
            // they signed and warn before it ends. Off: never recorded, never
            // shown; the home warning comes from the account status only.
            'record_own_certificate' => (bool) env('KISARA_APP_TTE_RECORD_OWN_CERT', false),
            // Verifications running at once, app and admin together; the next
            // one gets 503 tte_busy. Each holds a PHP worker up to 90 s.
            'verify_slots' => (int) env('KISARA_APP_TTE_VERIFY_SLOTS', 3),
        ],
        // Push devices not seen (no app open) for this many days are deleted
        // by the daily prune. Never below 31: the app's offline idle is 30.
        'devices' => [
            'stale_days' => (int) env('KISARA_APP_DEVICE_STALE_DAYS', 35),
        ],
        // Inbox entries older than this are hidden and deleted by the daily prune.
        'notifications' => [
            'retention_days' => (int) env('KISARA_APP_NOTIFICATION_RETENTION_DAYS', 30),
        ],
        // New sign-in detector (FR-14, D-08 a): reads realm LOGIN events every
        // 30 seconds and notifies on a (client, network) unseen for window_days.
        'new_login' => [
            'enabled' => (bool) env('KISARA_APP_NEW_LOGIN_ENABLED', true),
            // Secret for hashing network prefixes. Empty = APP_KEY. Changing it
            // forgets every known network (one wave of notices).
            'salt' => env('KISARA_APP_NEW_LOGIN_SALT', ''),
            'window_days' => (int) env('KISARA_APP_NEW_LOGIN_WINDOW_DAYS', 90),
            'page_size' => (int) env('KISARA_APP_NEW_LOGIN_PAGE_SIZE', 100),
            'max_events_per_run' => (int) env('KISARA_APP_NEW_LOGIN_MAX_PER_RUN', 500),
        ],
        // Sign-in approval (FR-27). The on/off switch is on the Aplikasi
        // Kisara page (database), not here. min_version_code is the first
        // app build that can answer a request; unset means no build
        // qualifies (fail closed) until the release that ships it is named.
        'login_approval' => [
            'min_version_code' => env('KISARA_APP_LOGIN_APPROVAL_MIN_VERSION_CODE'),
            // Keycloak calls per minute per API token (/login-approval/*).
            'rate_limit_per_minute' => (int) env('KISARA_APP_LOGIN_APPROVAL_RATE_PER_MINUTE', 6000),
        ],
    ],

    /*
    | Kisara Mail health (its NFR-07): Nawasara reads Kisara Mail's failure
    | counters every 5 minutes and alerts on Telegram above the ratio.
    | Empty URL = off (every environment except production).
    | Production: http://10.1.1.35:8080/internal/metrics
    */
    'kisara_mail' => [
        'metrics_url' => env('KISARA_MAIL_METRICS_URL', ''),
        'imap_failure_ratio' => (float) env('KISARA_MAIL_IMAP_FAILURE_RATIO', 0.05),
        'min_attempts' => (int) env('KISARA_MAIL_MIN_ATTEMPTS', 10),
    ],

    /*
    | How fresh a login must be (seconds since `auth_time`) before an action
    | that changes sign-in methods or reveals a secret is allowed. Older
    | logins get `max_age=0` added to the Keycloak redirect, which forces the
    | user to sign in again on the way.
    */
    'recent_auth_seconds' => (int) env('ASN_PORTAL_RECENT_AUTH_SECONDS', 300),

    // Requests per minute per signed-in user (keyed on `sub`, not IP:
    // a whole office sits behind one public address).
    'rate_limit_per_minute' => (int) env('ASN_PORTAL_RATE_PER_MINUTE', 60),

    // Requests per minute per IP on the public endpoints (guest pages).
    'public_rate_limit_per_minute' => (int) env('ASN_PORTAL_PUBLIC_RATE_PER_MINUTE', 120),

    // MFA reset requests per minute per REAL client IP (X-Portal-Client-IP),
    // on top of the per-NIP code limits below.
    'mfa_reset_rate_per_minute' => (int) env('ASN_PORTAL_MFA_RESET_RATE_PER_MINUTE', 10),

    /*
    | Employee realm. Null = the default KeycloakClient (Vault group
    | `keycloak`), which is the employee realm in every Nawasara install.
    */
    'keycloak' => [
        'realm' => env('ASN_PORTAL_KC_REALM'),
        'vault_group' => env('ASN_PORTAL_KC_VAULT_GROUP'),

        // Backup codes (CONFIGURE_RECOVERY_AUTHN_CODES). OFF until the realm
        // can USE them: as of 30 Oct 2026 the required action is not
        // registered in asn-productions, and the Simashebat browser flow has
        // no step that accepts a backup code (OTP Form is REQUIRED). Codes
        // that are never accepted at sign-in are worse than none: people
        // would count on them when their phone is lost.
        'backup_codes' => (bool) env('ASN_PORTAL_BACKUP_CODES', false),

        // Klien yang memakai token offline_access (sesi 30 hari). Sesi
        // offline TIDAK muncul di daftar sesi biasa dan TIDAK ikut berakhir
        // saat sesi online dihapus, jadi "Keluar dari semua perangkat lain"
        // harus mencarinya per klien. Aplikasi baru yang memakai sesi 30 hari
        // WAJIB ditambahkan di sini, atau laptop yang hilang tetap masuk.
        'offline_session_clients' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'ASN_PORTAL_OFFLINE_CLIENTS',
            'asn-v2,asn-portal-production,kisara-mail,kisara-workspace-web,kisara-pdf,kisara-android',
        ))))),
    ],

    // One-time codes (MFA reset, WhatsApp verification). See OtpChallenge.
    'otp' => [
        'ttl_minutes' => (int) env('ASN_PORTAL_OTP_TTL_MINUTES', 15),
        'max_sends' => (int) env('ASN_PORTAL_OTP_MAX_SENDS', 3),
        'send_window_minutes' => (int) env('ASN_PORTAL_OTP_SEND_WINDOW_MINUTES', 10),
        'max_verify_attempts' => (int) env('ASN_PORTAL_OTP_MAX_VERIFY_ATTEMPTS', 5),
    ],

    'whatsapp' => [
        // OFF by default: production has run without WhatsApp verification
        // since the WAGO number was banned. See WhatsappController.
        'verification_enabled' => (bool) env('ASN_PORTAL_WA_VERIFICATION', false),

        // Vault group holding the WAGO gateway (fields api_base, api_key).
        'vault_group' => env('ASN_PORTAL_WA_VAULT_GROUP', 'whatsapp'),
    ],

    'mail' => [
        // Forwarders from an official mailbox may only point at these
        // domains (and their subdomains). See ForwardingPolicy for why.
        'forward_allowed_domains' => array_filter(array_map('trim', explode(',', env('ASN_PORTAL_MAIL_FORWARD_DOMAINS', 'ponorogo.go.id')))),
    ],

    // How far back "Aktivitas" looks. Must not exceed what the Keycloak
    // realm keeps (events expiration) and what the privacy policy promises.
    'activity_days' => (int) env('ASN_PORTAL_ACTIVITY_DAYS', 90),

    // Where a sign-in came from (Perangkat, checkup, failed sign-ins). See
    // IpPlace for why only another country counts as "unusual".
    'location' => [
        // Public IPs are looked up through nawasara/secscan (ipinfo.io). Off
        // = only the networks below get a name.
        'enabled' => (bool) env('ASN_PORTAL_IP_LOCATION', true),
        'home_country' => 'ID',
        // CIDR => name. Matched before any lookup and never sent outside.
        'networks' => [
            '103.109.206.0/24' => 'Jaringan Diskominfo',
        ],
    ],

    /*
    | Akses Layanan Kisara: who may use which Kisara app during the pilot
    | (KisaraAccess, admin page "Akses Layanan Kisara", GET /api/v1/kisara/access/{nip}).
    |
    | `apps` is the registry of app keys. A new Kisara tool is one entry here:
    | its key (lowercase, dashes) is what the API's `?app=` and the launcher's
    | audience use. Never name an app `all` (that is the launcher audience for
    | everyone). `opd_override` shows the "OPD (koreksi SIMAS)" field for that
    | app; only Kisara Workspace reads it (Folder OPD).
    |
    | Removing an entry does not delete its rows: the app simply stops being
    | asked about, and the API answers 422 unknown_app for it.
    */
    'access' => [
        'apps' => [
            'workspace' => [
                'label' => 'Kisara Workspace',
                'short' => 'Workspace',
                'description' => 'Docs, Sheets, Slides, dan Drive',
                'opd_override' => true,
            ],
            'mail' => [
                'label' => 'Kisara Mail',
                'short' => 'Mail',
                'description' => 'patra.ponorogo.go.id',
                'opd_override' => false,
            ],
            // Kisara Mobile modules (FR-18). Keys start with
            // `kisara-app-`; /me reports them without the prefix (attendance, pilot).
            'kisara-app-attendance' => [
                'label' => 'Kisara Mobile: Presensi',
                'short' => 'Presensi',
                'description' => 'Modul presensi di aplikasi Kisara Mobile',
                'opd_override' => false,
            ],
            'kisara-app-pilot' => [
                'label' => 'Kisara Mobile: Uji coba',
                'short' => 'Uji coba',
                'description' => 'Modul uji coba di aplikasi Kisara Mobile',
                'opd_override' => false,
            ],
            // Pilot group of sign-in approval (FR-27): used while the admin
            // switch `login_approval` is on `pilot`.
            'kisara-app-login-approval' => [
                'label' => 'Kisara Mobile: Persetujuan masuk',
                'short' => 'Persetujuan masuk',
                'description' => 'Grup uji coba persetujuan masuk lewat aplikasi Kisara (pengganti kode OTP)',
                'opd_override' => false,
            ],
        ],
        // Pilot stages, shared by every app. Stage 3 is not a row: it is what
        // the API reports when an app is open to every ASN.
        'stages' => [
            0 => 'Tahap 0: pemilik',
            1 => 'Tahap 1: Diskominfo',
            2 => 'Tahap 2: OPD pilot',
        ],
        // How long the kill switch / open-to-all flags are cached. Callers
        // add their own cache (Kisara Mail and Workspace Web: 60 s), so a
        // change reaches every door within about 90 seconds.
        'settings_cache_seconds' => 30,
        // Calls per minute per caller IP on GET /kisara/access/{nip}. Kisara
        // Mail asks once per signed-in person per minute.
        'rate_limit_per_minute' => (int) env('ASN_PORTAL_ACCESS_RATE_PER_MINUTE', 600),
    ],

    // The 9-dot launcher (GET /api/v1/kisara/launcher, ADR 0006). Entries
    // themselves live in the catalog (launcher_* columns); only the section
    // titles and the "Semua aplikasi" link are set here.
    'launcher' => [
        'sections' => [
            'workspace' => 'Kisara Workspace',
            'ecosystem' => 'Ekosistem Kisara',
        ],
        // Title of the `regional` section, Kisara app only (GET
        // /kisara-app/launcher); the web menu never shows it. Kept out of
        // `sections` because the admin "Bagian" select lists those.
        'regional_label' => 'Aplikasi Perangkat Daerah',
        // Rows Portal ASN lists that are Kisara products, not regional apps
        // (e.g. kisara-workspace, already covered by Docs/Sheets/Slides/
        // Drive): slugs starting with one of these, case-insensitive, stay
        // out of the app's regional section.
        'regional_exclude_slug_prefixes' => ['kisara-'],
        // Kisara Workspace host (ADR 0002): LauncherSeeder builds the Docs,
        // Sheets, Slides and Drive links from it.
        'workspace_url' => env('ASN_PORTAL_LAUNCHER_WORKSPACE_URL', 'https://docs.ponorogo.go.id'),
        'all_apps_label' => 'Semua aplikasi',
        // Akun Kisara's full app list, the one place every SSO app is shown.
        'all_apps_url' => env('ASN_PORTAL_LAUNCHER_ALL_APPS_URL', 'https://asn-account.ponorogo.go.id/apps'),
        // Calls per minute per caller IP. Callers cache for 5 minutes, so
        // a normal day is a handful per minute per product.
        'rate_limit_per_minute' => (int) env('ASN_PORTAL_LAUNCHER_RATE_PER_MINUTE', 300),
    ],

];
