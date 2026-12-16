<?php

namespace Nawasara\AsnPortal\Services\Tte;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * PDFs uploaded on the admin Cek TTE page live briefly in Livewire's
 * temporary upload directory. The page deletes them as soon as they are
 * checked or refused; this list catches the rest (upload abandoned, browser
 * closed): purge() runs every 5 minutes and deletes the ones older than
 * MAX_AGE_MINUTES (review S3). Only files this page registered are touched,
 * never other packages' uploads.
 */
class TteAdminUploads
{
    public const CACHE_KEY = 'nawasara-asn-portal:tte-admin-uploads';

    public const MAX_AGE_MINUTES = 15;

    private const LOCK_KEY = 'nawasara-asn-portal:tte-admin-uploads-lock';

    public function remember(string $filename): void
    {
        if (! self::safeName($filename)) {
            return;
        }

        Cache::lock(self::LOCK_KEY, 10)->block(5, function () use ($filename) {
            $list = (array) Cache::get(self::CACHE_KEY, []);
            $list[$filename] = time();
            Cache::put(self::CACHE_KEY, $list, now('UTC')->addDay());
        });
    }

    /** Deletes registered uploads older than MAX_AGE_MINUTES. Returns how many. */
    public function purge(): int
    {
        $started = microtime(true);
        $removed = 0;

        try {
            Cache::lock(self::LOCK_KEY, 30)->block(5, function () use (&$removed) {
                $list = (array) Cache::get(self::CACHE_KEY, []);
                $cutoff = time() - self::MAX_AGE_MINUTES * 60;
                foreach ($list as $filename => $at) {
                    if ((int) $at > $cutoff) {
                        continue;
                    }
                    if (self::safeName((string) $filename)) {
                        FileUploadConfiguration::storage()->delete(FileUploadConfiguration::path((string) $filename));
                        $removed++;
                    }
                    unset($list[$filename]);
                }
                Cache::put(self::CACHE_KEY, $list, now('UTC')->addDay());
            });
        } catch (\Throwable $e) {
            Log::error('tte.admin uploads purge failed', ['removed' => $removed, 'error' => $e::class]);

            return $removed;
        }

        Log::info('tte.admin uploads purge completed', ['removed' => $removed, 'duration_ms' => (int) round((microtime(true) - $started) * 1000)]);

        return $removed;
    }

    /** A bare file name as Livewire makes them: no directory part. */
    private static function safeName(string $filename): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._=+-]{0,250}$/', $filename) === 1;
    }
}
