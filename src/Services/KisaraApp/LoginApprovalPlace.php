<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Nawasara\AsnPortal\Support\IpPlace;

/**
 * Approximate place of a sign-in approval request ("sekitar Ponorogo"),
 * shown on the phone (FR-27).
 *
 * Its own lookup rather than the portal's or secscan's geolocation service,
 * because that one logs the address on failure and caches under the plain
 * address
 * (NFR-O05: no full IP in logs). Here:
 *  - known networks (office, private ranges) are named locally and never
 *    leave the building (IpPlace::known),
 *  - otherwise the address is sent to the geolocation provider (the same
 *    endpoint and token secscan is configured with) with a short timeout,
 *  - the answer is cached under an HMAC of the address, never the address,
 *  - a failure logs only the error class or HTTP status.
 */
class LoginApprovalPlace
{
    /** A slow provider must not hold the worker: the push has already gone out. */
    public const TIMEOUT_SECONDS = 1;

    public const CACHE_DAYS = 30;

    public const MISS_MINUTES = 15;

    /** Place label for the address, or null when unknown. Never throws. */
    public function label(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $known = IpPlace::known($ip, (array) config('nawasara-asn-portal.location.networks', []));
        if ($known !== null) {
            return $known['label'];
        }

        if (! config('nawasara-asn-portal.location.enabled', true) || ! config('nawasara-secscan.geolocation.enabled', true)) {
            return null;
        }

        $key = self::cacheKey($ip, (string) config('app.key'));
        try {
            $cached = Cache::get($key);
        } catch (\Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return $cached['label'];
        }

        $label = $this->fetch($ip);
        try {
            Cache::put($key, ['label' => $label], $label === null ? now()->addMinutes(self::MISS_MINUTES) : now()->addDays(self::CACHE_DAYS));
        } catch (\Throwable) {
            // No cache: the next request asks the provider again.
        }

        return $label;
    }

    /** Cache key: an HMAC of the address with the app secret, so a cache dump does not list addresses. */
    public static function cacheKey(string $ip, string $secret): string
    {
        return 'login-approval:place:'.hash_hmac('sha256', $ip, $secret);
    }

    /**
     * Label from an ipinfo-shaped answer (`country` is the ISO code), same
     * wording as the account portal (IpPlace::fromGeo). Null for a bogon or
     * an answer without a country.
     *
     * @param  array<string, mixed>  $data
     */
    public static function labelFrom(array $data, string $homeCountry): ?string
    {
        if (isset($data['bogon']) || ! is_string($data['country'] ?? null) || $data['country'] === '') {
            return null;
        }

        $place = IpPlace::fromGeo([
            'country' => $data['country'],
            'country_code' => $data['country'],
            'city' => is_string($data['city'] ?? null) ? $data['city'] : null,
        ], $homeCountry);

        return $place['label'] ?? null;
    }

    private function fetch(string $ip): ?string
    {
        $endpoint = rtrim((string) config('nawasara-secscan.geolocation.endpoint', 'https://ipinfo.io'), '/');
        $token = (string) config('nawasara-secscan.geolocation.token', '');

        try {
            $request = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::TIMEOUT_SECONDS)->acceptJson();
            if ($token !== '') {
                $request = $request->withToken($token);
            }
            $response = $request->get($endpoint.'/'.$ip.'/json');
        } catch (\Throwable $e) {
            Log::info('login_approval.place_failed', ['error' => $e::class]);

            return null;
        }

        if (! $response->successful() || ! is_array($response->json())) {
            Log::info('login_approval.place_failed', ['status' => $response->status()]);

            return null;
        }

        return self::labelFrom($response->json(), (string) config('nawasara-asn-portal.location.home_country', 'ID'));
    }
}
