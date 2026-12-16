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
