<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * IP pengunjung. Request toko online datang dari server Next.js, jadi semua pelanggan terlihat memakai
 * IP server itu. Bila request membawa X-Storefront-Key yang benar, header X-Client-IP (diisi Next.js dari
 * IP asli yang diteruskan nginx) dipakai untuk rate limit dan audit log. Tanpa kunci yang benar header itu
 * diabaikan, supaya orang luar tidak bisa memalsukan IP.
 */
final class ClientIp
{
    public static function isStorefront(Request $request): bool
    {
        $key = (string) config('services.storefront.key');
        $sent = (string) $request->header('X-Storefront-Key');

        return $key !== '' && $sent !== '' && hash_equals($key, $sent);
    }

    public static function of(Request $request): ?string
    {
        if (self::isStorefront($request)) {
            $forwarded = trim((string) $request->header('X-Client-IP'));

            if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
                return $forwarded;
            }
        }

        return $request->ip();
    }
}
