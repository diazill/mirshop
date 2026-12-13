<?php

namespace App\Exceptions;

/**
 * Error API akun pelanggan toko online: {code, message, details}. Pesan berbahasa Indonesia dan boleh
 * ditampilkan apa adanya oleh toko online.
 */
class CustomerAccountException extends BusinessException
{
    /**
     * @param  array<string, mixed>  $details_
     * @param  array<string, string>  $headers_
     */
    public function __construct(
        private readonly string $code_,
        string $message,
        private readonly int $status_ = 422,
        private readonly array $details_ = [],
        private readonly array $headers_ = [],
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->code_;
    }

    public function status(): int
    {
        return $this->status_;
    }

    public function details(): array
    {
        return $this->details_;
    }

    public function headers(): array
    {
        return $this->headers_;
    }

    public static function wrongCredentials(): self
    {
        return new self('KREDENSIAL_SALAH', 'Email atau kata sandi salah.', 401);
    }

    public static function inactive(): self
    {
        return new self('AKUN_NONAKTIF', 'Akun ini dinonaktifkan. Hubungi toko untuk bantuan.', 403);
    }

    public static function emailTaken(): self
    {
        return new self('EMAIL_SUDAH_TERDAFTAR', 'Email ini sudah terdaftar. Silakan masuk.');
    }

    public static function phoneTaken(): self
    {
        return new self('HP_SUDAH_TERDAFTAR', 'Nomor HP ini sudah dipakai akun lain.');
    }

    public static function emailNeedsLogin(): self
    {
        return new self(
            'EMAIL_PERLU_MASUK_DULU',
            'Email ini sudah terdaftar tetapi belum diverifikasi. Masuk dengan kata sandi, lalu tautkan akun Google dari halaman profil.',
            409,
        );
    }

    public static function invalidGoogleToken(): self
    {
        return new self('GOOGLE_TOKEN_TIDAK_VALID', 'Login Google gagal. Silakan coba lagi.', 401);
    }

    public static function googleTaken(): self
    {
        return new self('GOOGLE_SUDAH_TERTAUT', 'Akun Google ini sudah tertaut ke akun lain.');
    }

    public static function wrongOtp(int $remaining): self
    {
        return new self(
            'OTP_SALAH',
            $remaining > 0 ? "Kode salah. Sisa {$remaining} kali percobaan." : 'Kode salah. Minta kode baru.',
            422,
            ['remaining_attempts' => $remaining],
        );
    }

    public static function otpExpired(): self
    {
        return new self('OTP_KEDALUWARSA', 'Kode sudah tidak berlaku. Minta kode baru.');
    }

    public static function otpTooFrequent(int $retryAfter): self
    {
        return new self(
            'OTP_TERLALU_SERING',
            "Terlalu sering meminta kode. Coba lagi dalam {$retryAfter} detik.",
            429,
            ['retry_after' => $retryAfter],
            ['Retry-After' => (string) $retryAfter],
        );
    }

    public static function otpUnavailable(): self
    {
        return new self('OTP_BELUM_TERSEDIA', 'Masuk dengan nomor HP belum tersedia. Gunakan cara masuk lain.', 503);
    }

    public static function otpSendFailed(): self
    {
        return new self('OTP_GAGAL_DIKIRIM', 'Kode gagal dikirim lewat WhatsApp. Coba lagi sebentar lagi.', 503);
    }

    public static function googleUnavailable(): self
    {
        return new self('GOOGLE_BELUM_TERSEDIA', 'Masuk dengan Google belum tersedia. Gunakan cara masuk lain.', 503);
    }

    public static function nameRequired(): self
    {
        return new self('NAMA_DIPERLUKAN', 'Nomor ini belum terdaftar. Isi nama untuk membuat akun baru.');
    }

    /** @param  array<int, string>  $orderNumbers */
    public static function ordersInProgress(array $orderNumbers): self
    {
        return new self(
            'PESANAN_MASIH_BERJALAN',
            'Akun belum bisa dihapus karena masih ada pesanan yang berjalan. Tunggu sampai pesanan selesai, atau batalkan pesanannya dulu.',
            409,
            ['orders' => $orderNumbers],
        );
    }

    public static function lastLoginMethod(): self
    {
        return new self('CARA_MASUK_TERAKHIR', 'Ini satu-satunya cara masuk ke akun Anda. Tambahkan cara masuk lain terlebih dahulu.');
    }
}
