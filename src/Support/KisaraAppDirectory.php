<?php

namespace Nawasara\AsnPortal\Support;

/**
 * Pure rules behind the ASN directory of the Kisara app (FR-28, D-17,
 * NFR-S14): what a search may ask, what a row and a detail may show, the
 * opaque person id, and what a request log line may carry.
 *
 * Allow-list on purpose (AGENTS.md §10a): a list row is id, name, jabatan
 * and OPD; a detail adds NIP, unit and email. Nothing else of the Keycloak
 * account (phone, address, raw attributes) ever leaves the API.
 */
final class KisaraAppDirectory
{
    public const PAGE_SIZE = 20;

    /** Deepest page served: 20 000 rows, above the whole directory (~11.8k). */
    public const MAX_PAGE = 1000;

    public const MIN_TEXT_LENGTH = 3;

    public const MIN_NIP_DIGITS = 6;

    public const NIP_LENGTH = 18;

    public const MAX_QUERY_LENGTH = 100;

    /** Words of a text search; each one must match name, jabatan or OPD. */
    public const MAX_TERMS = 5;

    public const MAX_OPD_CODE_LENGTH = 64;

    public const QUERY_NONE = 'none';

    public const QUERY_TEXT = 'text';

    public const QUERY_NIP = 'nip';

    public const QUERY_INVALID = 'invalid';

    public const DEFAULT_PER_MINUTE = 30;

    /** Eight zero bytes after the row id inside the id block: a forged id fails this check. */
    private const ID_TAG = "\0\0\0\0\0\0\0\0";

    /**
     * `q` of GET /directory. Digits only (spaces allowed, the app groups a
     * NIP) is a NIP prefix of 6 to 18 digits; anything else is text of at
     * least 3 characters, split into at most MAX_TERMS words.
     *
     * @return array{kind: string, terms: list<string>}
     */
    public static function parseQuery(mixed $raw): array
    {
        if ($raw === null) {
            return ['kind' => self::QUERY_NONE, 'terms' => []];
        }
        if (! is_string($raw)) {
            return ['kind' => self::QUERY_INVALID, 'terms' => []];
        }

        $q = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($q === '') {
            return ['kind' => self::QUERY_NONE, 'terms' => []];
        }

        if (preg_match('/^[\d ]+$/', $q) === 1) {
            $digits = str_replace(' ', '', $q);
            $length = strlen($digits);

            return $length >= self::MIN_NIP_DIGITS && $length <= self::NIP_LENGTH
                ? ['kind' => self::QUERY_NIP, 'terms' => [$digits]]
                : ['kind' => self::QUERY_INVALID, 'terms' => []];
        }

        $length = mb_strlen($q);
        if ($length < self::MIN_TEXT_LENGTH || $length > self::MAX_QUERY_LENGTH) {
            return ['kind' => self::QUERY_INVALID, 'terms' => []];
        }

        return ['kind' => self::QUERY_TEXT, 'terms' => array_slice(explode(' ', $q), 0, self::MAX_TERMS)];
    }

    /** `%term%` for LIKE, with the LIKE wildcards of the term escaped. */
    public static function containsPattern(string $term): string
    {
        return '%'.addcslashes($term, '%_\\').'%';
    }

    /** `digits%` for a NIP prefix; the digits were checked by parseQuery. */
    public static function prefixPattern(string $digits): string
    {
        return addcslashes($digits, '%_\\').'%';
    }

    /** 1 when absent; null when not an integer within 1..MAX_PAGE. */
    public static function parsePage(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return 1;
        }
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }
        $raw = (string) $raw;
        if (preg_match('/^\d{1,5}$/', $raw) !== 1) {
            return null;
        }
        $page = (int) $raw;

        return $page >= 1 && $page <= self::MAX_PAGE ? $page : null;
    }

    /**
     * `opd` filter: an OPD code from GET /opds, or empty for all.
     *
     * @return array{valid: bool, code: ?string}
     */
    public static function parseOpd(mixed $raw): array
    {
        if ($raw === null) {
            return ['valid' => true, 'code' => null];
        }
        if (! is_string($raw)) {
            return ['valid' => false, 'code' => null];
        }
        $code = trim($raw);
        if ($code === '') {
            return ['valid' => true, 'code' => null];
        }

        return mb_strlen($code) <= self::MAX_OPD_CODE_LENGTH ? ['valid' => true, 'code' => $code] : ['valid' => false, 'code' => null];
    }

    /** One row more than a page, to know whether another page follows. */
    public static function fetchSize(): int
    {
        return self::PAGE_SIZE + 1;
    }

    public static function offset(int $page): int
    {
        return ($page - 1) * self::PAGE_SIZE;
    }

    /**
     * @template T
     *
     * @param  list<T>  $rows  up to fetchSize() rows
     * @return array{rows: list<T>, has_more: bool}
     */
    public static function slice(array $rows): array
    {
        return ['rows' => array_slice($rows, 0, self::PAGE_SIZE), 'has_more' => count($rows) > self::PAGE_SIZE];
    }

    /**
     * Cache key of an initial-list page (no q, no OPD), or null when the
     * request is not that list. The initial list is the same for every ASN
     * and costs a join and sort over the whole directory (~150 ms on 12k
     * rows); searches and OPD pages are narrower and not cached.
     *
     * @param  array{kind: string, terms: list<string>}  $query
     */
    public static function initialListCacheKey(array $query, ?string $opdCode, int $page): ?string
    {
        return $query['kind'] === self::QUERY_NONE && $opdCode === null
            ? 'nawasara-asn-portal:kisara-app:directory-initial:'.$page
            : null;
    }

    /**
     * The columns a list row needs, so a cached page holds no NIP or email.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function listFields(array $row): array
    {
        $kept = [];
        foreach (['kc_id', 'first_name', 'last_name', 'nama', 'nama_jabatan', 'skpd', 'opd_name'] as $field) {
            $kept[$field] = $row[$field] ?? null;
        }

        return $kept;
    }

    /**
     * Listed: a NIP account (18 digits), never the store reviewer's stand-in
     * NIP. The query applies the same rule in SQL; this is the second check
     * on a detail.
     */
    public static function isListedUsername(string $username): bool
    {
        return preg_match('/^\d{18}$/', $username) === 1 && $username !== KisaraAppIdentity::REVIEWER_NIP;
    }

    /**
     * Opaque person id: the internal row id and an 8-byte zero tag, as one
     * AES-256 block under a key derived from APP_KEY. A single block used as
     * a keyed permutation (not encryption of a message, so no IV or mode
     * question): stable for a row, unrelated between neighbouring rows, not
     * the NIP, and a guessed id passes the tag check once in 2^64.
     */
    public static function encodeId(int $rowId, string $appKey): string
    {
        $block = openssl_encrypt(pack('J', $rowId).self::ID_TAG, 'aes-256-ecb', self::idKey($appKey), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if ($block === false) {
            throw new \RuntimeException('Directory id could not be encoded.');
        }

        return bin2hex($block);
    }

    /** Row id of an opaque id, or null when it was not made with this key. */
    public static function decodeId(string $id, string $appKey): ?int
    {
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1 || $appKey === '') {
            return null;
        }
        $plain = openssl_decrypt((string) hex2bin($id), 'aes-256-ecb', self::idKey($appKey), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if (! is_string($plain) || strlen($plain) !== 16 || ! hash_equals(self::ID_TAG, substr($plain, 8))) {
            return null;
        }
        $rowId = unpack('J', substr($plain, 0, 8))[1];

        return is_int($rowId) && $rowId > 0 ? $rowId : null;
    }

    private static function idKey(string $appKey): string
    {
        if ($appKey === '') {
            throw new \RuntimeException('APP_KEY is required for directory ids.');
        }

        return hash_hmac('sha256', 'kisara-app-directory-id', $appKey, true);
    }

    /**
     * One list row. `$row` carries kc_id, first_name, last_name, nama,
     * nama_jabatan, skpd, opd_name.
     *
     * @param  array<string, mixed>  $row
     * @return array{id: string, name: string, jabatan: ?string, opd: ?string}
     */
    public static function presentItem(array $row, string $appKey): array
    {
        return [
            'id' => self::encodeId((int) $row['kc_id'], $appKey),
            'name' => self::name($row),
            'jabatan' => self::text($row['nama_jabatan'] ?? null),
            'opd' => self::opd($row),
        ];
    }

    /**
     * One person. The email is the ASN's own Kisara Mail mailbox when there is
     * one, else the account email even when private (D-17).
     *
     * @param  array<string, mixed>  $row  presentItem() fields plus username, unit, email
     * @return array{name: string, nip: string, jabatan: ?string, unit: ?string, opd: ?string, email: ?string, email_is_official: bool}
     */
    public static function presentDetail(array $row, ?string $mailbox): array
    {
        $mailbox = self::text($mailbox);
        $email = $mailbox ?? self::text($row['email'] ?? null);

        return [
            'name' => self::name($row),
            'nip' => (string) $row['username'],
            'jabatan' => self::text($row['nama_jabatan'] ?? null),
            'unit' => self::text($row['unit'] ?? null),
            'opd' => self::opd($row),
            'email' => $email !== null ? strtolower($email) : null,
            'email_is_official' => $mailbox !== null,
        ];
    }

    /**
     * Request summary for the log: the kind and length of the search, never
     * the term itself (NFR-S14), nor any NIP or email.
     *
     * @param  array{kind: string, terms: list<string>}  $query
     * @return array{query_kind: string, query_length: int, opd_filter: bool, page: int, results: int, has_more: bool}
     */
    public static function searchLogContext(array $query, bool $opdFilter, int $page, int $results, bool $hasMore): array
    {
        return [
            'query_kind' => $query['kind'],
            'query_length' => mb_strlen(implode(' ', $query['terms'])),
            'opd_filter' => $opdFilter,
            'page' => $page,
            'results' => $results,
            'has_more' => $hasMore,
        ];
    }

    /** Configured value when it is a positive integer, else DEFAULT_PER_MINUTE (NFR-S14). */
    public static function perMinute(mixed $configured): int
    {
        $value = is_numeric($configured) ? (int) $configured : 0;

        return $value > 0 ? $value : self::DEFAULT_PER_MINUTE;
    }

    /** Own bucket per account, apart from the general /kisara-app limit. */
    public static function rateLimitKey(?string $sub, string $ip): string
    {
        return $sub !== null && $sub !== '' ? 'kisara-app-directory:'.$sub : 'kisara-app-directory-ip:'.$ip;
    }

    /** @param  array<string, mixed>  $row */
    private static function name(array $row): string
    {
        return self::text($row['nama'] ?? null)
            ?? self::text(trim(((string) ($row['first_name'] ?? '')).' '.((string) ($row['last_name'] ?? ''))))
            ?? '';
    }

    /** @param  array<string, mixed>  $row */
    private static function opd(array $row): ?string
    {
        return self::text($row['opd_name'] ?? null) ?? self::text($row['skpd'] ?? null);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value !== '' ? $value : null;
    }
}
