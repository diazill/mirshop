<?php

namespace App\Services\CustomerAuth;

use App\Exceptions\CustomerAccountException;
use App\Models\CustomerAccount;
use App\Models\CustomerOtp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * OTP 6 angka lewat WhatsApp. Berlaku 5 menit, maksimal 5 percobaan, sekali pakai; meminta kode baru
 * membatalkan kode lama. Batas permintaan: per nomor 1/menit dan 5/jam, per IP pengunjung 20/jam.
 */
class OtpService
{
    public const RESEND_SECONDS = 60;

    private const LIMITS = [
        // [awalan kunci, maks, detik]
        ['phone-minute', 1, 60],
        ['phone-hour', 5, 3600],
    ];

    private const IP_LIMIT = [20, 3600];

    public function __construct(private readonly WhatsAppSender $sender)
    {
    }

    /**
     * Kirim kode baru ke nomor (628xxx). $account diisi untuk tujuan yang terikat akun (ganti_hp, hapus_akun).
     *
     * @throws CustomerAccountException OTP_TERLALU_SERING / OTP_BELUM_TERSEDIA / OTP_GAGAL_DIKIRIM
     */
    public function send(string $phone, string $purpose, ?CustomerAccount $account, ?string $clientIp): void
    {
        if (! $this->sender->available()) {
            throw CustomerAccountException::otpUnavailable();
        }

        $keys = array_map(fn (array $limit): array => ["otp:{$limit[0]}:{$phone}", $limit[1], $limit[2]], self::LIMITS);
        $keys[] = ['otp:ip:' . ($clientIp ?? '-'), self::IP_LIMIT[0], self::IP_LIMIT[1]];

        $retryAfter = 0;

        foreach ($keys as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
            }
        }

        if ($retryAfter > 0) {
            throw CustomerAccountException::otpTooFrequent(max(1, $retryAfter));
        }

        foreach ($keys as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($phone, $purpose, $account, $code): void {
            // Kode lama untuk nomor dan tujuan yang sama tidak berlaku lagi.
            CustomerOtp::query()->where('phone', $phone)->where('purpose', $purpose)->whereNull('consumed_at')->delete();

            CustomerOtp::query()->create([
                'phone' => $phone,
                'code_hash' => Hash::make($code),
                'purpose' => $purpose,
                'customer_account_id' => $account?->id,
                'expires_at' => now()->addMinutes(CustomerOtp::TTL_MINUTES),
            ]);
        });

        try {
            $this->sender->send($phone, $this->message($purpose, $code));
        } catch (Throwable $e) {
            Log::warning("OTP WhatsApp gagal dikirim ke {$phone}: " . $e->getMessage());

            throw CustomerAccountException::otpSendFailed();
        }
    }

    /**
     * Periksa kode tanpa memakainya (supaya kode tetap bisa dipakai setelah NAMA_DIPERLUKAN). Setiap
     * pemeriksaan menghitung satu percobaan. Panggil consume() setelah aksi berhasil.
     *
     * @throws CustomerAccountException OTP_SALAH / OTP_KEDALUWARSA
     */
    public function check(string $phone, string $purpose, string $code, ?CustomerAccount $account = null): CustomerOtp
    {
        $otp = CustomerOtp::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->when($account, fn ($q) => $q->where('customer_account_id', $account->id))
            ->latest('id')
            ->first();

        if (! $otp || $otp->expires_at->isPast() || $otp->attempts >= CustomerOtp::MAX_ATTEMPTS) {
            throw CustomerAccountException::otpExpired();
        }

        // Atomik: dua request bersamaan tidak bisa melewati batas percobaan.
        $counted = CustomerOtp::query()
            ->whereKey($otp->id)
            ->whereNull('consumed_at')
            ->where('attempts', '<', CustomerOtp::MAX_ATTEMPTS)
            ->increment('attempts');

        if ($counted === 0) {
            throw CustomerAccountException::otpExpired();
        }

        if (! Hash::check($code, $otp->code_hash)) {
            throw CustomerAccountException::wrongOtp(CustomerOtp::MAX_ATTEMPTS - $otp->attempts - 1);
        }

        return $otp;
    }

    /** Tandai kode sudah dipakai. Gagal bila kode yang sama sudah dipakai request lain. */
    public function consume(CustomerOtp $otp): void
    {
        $consumed = CustomerOtp::query()->whereKey($otp->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);

        if ($consumed === 0) {
            throw CustomerAccountException::otpExpired();
        }
    }

    private function message(string $purpose, string $code): string
    {
        $minutes = CustomerOtp::TTL_MINUTES;

        $intro = match ($purpose) {
            CustomerOtp::PURPOSE_CHANGE_PHONE => 'Kode verifikasi nomor HP MIR Pakan Ternak',
            CustomerOtp::PURPOSE_DELETE_ACCOUNT => 'Kode untuk MENGHAPUS akun MIR Pakan Ternak',
            default => 'Kode masuk MIR Pakan Ternak',
        };

        return "{$intro}: {$code}. Berlaku {$minutes} menit. Jangan berikan kode ini ke siapa pun.";
    }
}
