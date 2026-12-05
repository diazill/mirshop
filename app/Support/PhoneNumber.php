<?php

namespace App\Support;

/**
 * Nomor HP akun toko online: format internasional Indonesia tanpa tanda plus, mis. 6281234567890.
 * Berbeda dari Pelanggan toko (customers) yang menyimpan 08xxx: nomor ini dipakai untuk WhatsApp.
 */
final class PhoneNumber
{
    /** "+62 812-3456-7890", "0812 3456 7890", "812…" → "6281234567890". Tidak valid → null. */
    public static function normalize(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '' || preg_match('/[^0-9+\s().\-]/', $value)) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $value);

        $digits = match (true) {
            str_starts_with($digits, '62') => $digits,
            str_starts_with($digits, '0') => '62' . substr($digits, 1),
            str_starts_with($digits, '8') => '62' . $digits,
            default => '',
        };

        // Nomor seluler Indonesia: 628 + 7–12 angka.
        return preg_match('/^628\d{7,12}$/', $digits) ? $digits : null;
    }

    /** Aturan validasi Laravel untuk isian nomor HP. */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_string($value) || self::normalize($value) === null) {
                $fail('Nomor HP tidak valid. Contoh: 0812 3456 7890.');
            }
        };
    }
}
