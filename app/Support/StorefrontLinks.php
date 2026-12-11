<?php

namespace App\Support;

use App\Models\CustomerAccount;

/**
 * Tautan di email pelanggan mengarah ke toko online (Next.js), bukan ke API. Toko online meneruskan
 * parameternya ke endpoint API (POST /customer/email/verify, POST /customer/password/reset).
 *
 * Tautan verifikasi email ditandatangani HMAC dengan APP_KEY dan berlaku VERIFY_MINUTES menit. `hash` adalah
 * sha1 dari email saat tautan dibuat, jadi tautan untuk email lama tidak memverifikasi email baru.
 */
final class StorefrontLinks
{
    public const VERIFY_MINUTES = 60 * 24;

    public static function base(): string
    {
        return rtrim((string) config('services.storefront.url'), '/');
    }

    public static function storeName(): string
    {
        return (string) (StoreProfile::all()['store_name'] ?? config('app.name'));
    }

    public static function emailVerification(CustomerAccount $account): string
    {
        $expires = now()->addMinutes(self::VERIFY_MINUTES)->getTimestamp();
        $hash = sha1((string) $account->email);

        return self::base() . '/akun/verifikasi-email?' . http_build_query([
            'id' => $account->id,
            'hash' => $hash,
            'expires' => $expires,
            'signature' => self::signature($account->id, $hash, $expires),
        ]);
    }

    public static function signature(int|string $id, string $hash, int|string $expires): string
    {
        return hash_hmac('sha256', "customer-email-verify|{$id}|{$hash}|{$expires}", (string) config('app.key'));
    }

    /** Halaman detail pesanan di toko online (pembeli harus masuk). */
    public static function order(\App\Models\Order $order): string
    {
        return self::base() . '/akun/pesanan/' . $order->id;
    }

    public static function passwordReset(string $token, string $email): string
    {
        return self::base() . '/akun/reset-sandi?' . http_build_query(['token' => $token, 'email' => $email]);
    }
}
