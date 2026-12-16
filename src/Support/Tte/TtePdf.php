<?php

namespace Nawasara\AsnPortal\Support\Tte;

/**
 * Checks on an uploaded document before it goes to the Esign Client
 * (FR-36): a PDF (header `%PDF-` in the first 1024 bytes, as PDF readers
 * accept) of at most the configured size.
 */
final class TtePdf
{
    public const OK = 'ok';

    public const EMPTY = 'empty';

    public const NOT_PDF = 'not_pdf';

    public const TOO_LARGE = 'too_large';

    public const LENGTH_REQUIRED = 'length_required';

    public const MAX_PASSWORD = 256;

    public const DEFAULT_MAX_BYTES = 10 * 1024 * 1024;

    public static function check(string $bytes, int $maxBytes): string
    {
        if ($bytes === '') {
            return self::EMPTY;
        }
        if (strlen($bytes) > $maxBytes) {
            return self::TOO_LARGE;
        }

        return str_contains(substr($bytes, 0, 1024), '%PDF-') ? self::OK : self::NOT_PDF;
    }

    /**
     * A raw `application/pdf` body (review S5): its Content-Length must be
     * known and within the limit before the body is read. A chunked upload
     * has none and is refused.
     */
    public static function rawLength(?string $contentLength, int $maxBytes): string
    {
        if ($contentLength === null || preg_match('/^\d{1,12}$/', trim($contentLength)) !== 1) {
            return self::LENGTH_REQUIRED;
        }

        return (int) $contentLength > $maxBytes ? self::TOO_LARGE : self::OK;
    }

    /**
     * Optional document password: null/"" = none, a string of at most
     * MAX_PASSWORD bytes = that password, anything else (array, number,
     * longer) invalid (422).
     *
     * @return array{valid: bool, value: ?string}
     */
    public static function password(mixed $value): array
    {
        if ($value === null || $value === '') {
            return ['valid' => true, 'value' => null];
        }

        return is_string($value) && strlen($value) <= self::MAX_PASSWORD
            ? ['valid' => true, 'value' => $value]
            : ['valid' => false, 'value' => null];
    }

    /**
     * Whether the PDF has an encryption dictionary. Used only to explain a
     * refusal by BSrE as "password needed/wrong" instead of an outage; it
     * never blocks a document on its own (an owner-password-only PDF opens
     * without a password).
     */
    public static function looksEncrypted(string $bytes): bool
    {
        return str_contains($bytes, '/Encrypt');
    }
}
