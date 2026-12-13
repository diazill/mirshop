<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\CustomerAccountException;
use App\Http\Controllers\Controller;
use App\Models\CustomerAccount;
use App\Models\CustomerOtp;
use App\Services\CustomerAuth\CustomerAccountService;
use App\Services\CustomerAuth\GoogleTokenVerifier;
use App\Services\CustomerAuth\OtpService;
use App\Support\ClientIp;
use App\Support\PhoneNumber;
use App\Support\StorefrontLinks;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Daftar dan masuk akun pelanggan toko online. Dipanggil dari server Next.js dengan X-Storefront-Key dan
 * X-Client-IP, supaya batas percobaan dihitung per pengunjung, bukan per server toko online.
 */
#[Group('Akun pelanggan: masuk', 'Daftar, masuk, dan keluar akun toko online', weight: 6)]
class CustomerAuthController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly OtpService $otp,
    ) {
    }

    /**
     * Daftar dengan email dan kata sandi.
     *
     * Mengirim email verifikasi (tautan ke `/akun/verifikasi-email` di toko online). Akun yang emailnya belum
     * diverifikasi tetap boleh masuk. Email yang sudah dipakai → 422 `EMAIL_SUDAH_TERDAFTAR`.
     *
     * Bukti persetujuan (opsional): `terms_version` = tanggal berlaku Syarat & Ketentuan dan Kebijakan Privasi yang
     * disetujui, mis. `2026-12-11`; `age_confirmed: true` = pendaftar mencentang konfirmasi usia. Waktunya dicatat server.
     *
     * @unauthenticated
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:150'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
            'terms_version' => ['nullable', 'string', 'max:20'],
            'age_confirmed' => ['nullable', 'boolean'],
        ]);

        if (CustomerAccount::findByEmail($data['email'])) {
            throw CustomerAccountException::emailTaken();
        }

        try {
            $termsVersion = $data['terms_version'] ?? null;

            $account = new CustomerAccount([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
            ]);
            // Kolom persetujuan sengaja tidak fillable: hanya diisi di sini, dengan waktu server.
            $account->forceFill([
                'terms_version' => $termsVersion,
                'terms_accepted_at' => $termsVersion === null ? null : now(),
                'age_confirmed_at' => ($data['age_confirmed'] ?? false) ? now() : null,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            throw CustomerAccountException::emailTaken();
        }

        $this->accounts->sendVerificationEmail($account);

        return response()->json(['data' => $this->accounts->issueToken($account, isNew: true)], 201);
    }

    /**
     * Masuk dengan email dan kata sandi.
     *
     * Email tidak terdaftar dan kata sandi salah mendapat jawaban yang sama: 401 `KREDENSIAL_SALAH`.
     *
     * @unauthenticated
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:100'],
        ]);

        $account = CustomerAccount::findByEmail($data['email']);

        if ($account?->password === null) {
            // Hash tetap dihitung walau akun tidak ada, supaya waktu jawab tidak membocorkan email terdaftar.
            Hash::make($data['password']);

            throw CustomerAccountException::wrongCredentials();
        }

        if (! Hash::check($data['password'], $account->password)) {
            throw CustomerAccountException::wrongCredentials();
        }

        return response()->json(['data' => $this->accounts->issueToken($account)]);
    }

    /**
     * Masuk atau daftar dengan akun Google.
     *
     * Kirim `id_token` dari Google Sign-In. Email yang sudah terdaftar tapi belum diverifikasi → 409
     * `EMAIL_PERLU_MASUK_DULU`: pemiliknya masuk dengan kata sandi lalu menautkan Google dari profil.
     * Akun baru → `is_new: true`.
     *
     * @unauthenticated
     */
    public function google(Request $request, GoogleTokenVerifier $verifier): JsonResponse
    {
        $data = $request->validate(['id_token' => ['required', 'string', 'max:4096']]);

        [$account, $isNew] = $this->accounts->findOrCreateFromGoogle($verifier->verify($data['id_token']));

        return response()->json(['data' => $this->accounts->issueToken($account, $isNew)], $isNew ? 201 : 200);
    }

    /**
     * Minta kode OTP lewat WhatsApp.
     *
     * `purpose`: `login`. Selalu 200 bila format nomor valid, terdaftar atau tidak. Kode 6 angka, berlaku
     * 5 menit; meminta kode baru membatalkan kode lama. Batas: per nomor 1/menit dan 5/jam, per pengunjung
     * 20/jam → 429 `OTP_TERLALU_SERING` dengan `details.retry_after` (detik).
     *
     * @unauthenticated
     */
    public function otpRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:25', PhoneNumber::rule()],
            'purpose' => ['required', Rule::in([CustomerOtp::PURPOSE_LOGIN])],
        ]);

        $phone = PhoneNumber::normalize($data['phone']);
        $this->otp->send($phone, $data['purpose'], null, ClientIp::of($request));

        return response()->json([
            'message' => 'Kode dikirim lewat WhatsApp.',
            'data' => [
                'phone' => $phone,
                'expires_in' => CustomerOtp::TTL_MINUTES * 60,
                'resend_in' => OtpService::RESEND_SECONDS,
            ],
        ]);
    }

    /**
     * Masuk dengan nomor HP dan kode OTP.
     *
     * Nomor sudah terdaftar → masuk. Belum terdaftar → akun baru, dan `name` wajib: tanpa `name` dijawab 422
     * `NAMA_DIPERLUKAN` (kode belum terpakai), lalu kirim ulang dengan kode yang sama ditambah `name`.
     * Kode salah → 422 `OTP_SALAH` dengan `details.remaining_attempts`; kedaluwarsa/habis → `OTP_KEDALUWARSA`.
     *
     * @unauthenticated
     */
    public function otpVerify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:25', PhoneNumber::rule()],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'name' => ['nullable', 'string', 'min:2', 'max:100'],
        ]);

        $phone = PhoneNumber::normalize($data['phone']);
        $otp = $this->otp->check($phone, CustomerOtp::PURPOSE_LOGIN, $data['code']);
        $account = CustomerAccount::query()->where('phone', $phone)->first();

        if (! $account && blank($data['name'] ?? null)) {
            throw CustomerAccountException::nameRequired();
        }

        if ($account && ! $account->is_active) {
            throw CustomerAccountException::inactive();
        }

        [$account, $isNew] = DB::transaction(function () use ($otp, $account, $phone, $data): array {
            $this->otp->consume($otp);

            if ($account) {
                if ($account->phone_verified_at === null) {
                    $account->update(['phone_verified_at' => now()]);
                }

                return [$account, false];
            }

            try {
                // Savepoint: di PostgreSQL insert yang gagal membatalkan seluruh transaksi luar, jadi query
                // pengganti di bawah hanya bisa jalan bila kegagalannya dibatasi ke transaksi bersarang ini.
                return [DB::transaction(fn () => CustomerAccount::query()->create([
                    'name' => $data['name'],
                    'phone' => $phone,
                    'phone_verified_at' => now(),
                ])), true];
            } catch (UniqueConstraintViolationException) {
                return [CustomerAccount::query()->where('phone', $phone)->firstOrFail(), false];
            }
        });

        $this->accounts->linkCustomerByVerifiedPhone($account);

        return response()->json(['data' => $this->accounts->issueToken($account, $isNew)], $isNew ? 201 : 200);
    }

    /**
     * Keluar: mencabut token yang sedang dipakai.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Berhasil keluar.']);
    }

    /**
     * Verifikasi email dari tautan di email.
     *
     * Toko online meneruskan parameter tautan `/akun/verifikasi-email?id=…&hash=…&expires=…&signature=…`.
     * Tidak perlu login. Tautan rusak → 422 `TAUTAN_TIDAK_VALID`; lewat 24 jam → 422 `TAUTAN_KEDALUWARSA`.
     *
     * @unauthenticated
     */
    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'hash' => ['required', 'string', 'max:64'],
            'expires' => ['required', 'integer'],
            'signature' => ['required', 'string', 'max:128'],
        ]);

        $invalid = new CustomerAccountException('TAUTAN_TIDAK_VALID', 'Tautan verifikasi tidak valid. Minta kirim ulang email verifikasi.');

        if (! hash_equals(StorefrontLinks::signature($data['id'], $data['hash'], $data['expires']), $data['signature'])) {
            throw $invalid;
        }

        if ((int) $data['expires'] < now()->getTimestamp()) {
            throw new CustomerAccountException('TAUTAN_KEDALUWARSA', 'Tautan verifikasi sudah kedaluwarsa. Minta kirim ulang email verifikasi.');
        }

        $account = CustomerAccount::query()->find($data['id']);

        // Email sudah diganti sejak tautan dibuat: tautan lama tidak memverifikasi email baru.
        if (! $account || $account->email === null || ! hash_equals(sha1($account->email), $data['hash'])) {
            throw $invalid;
        }

        if ($account->email_verified_at === null) {
            $account->forceFill(['email_verified_at' => now()])->save();
        }

        return response()->json([
            'message' => 'Email berhasil diverifikasi.',
            'data' => ['email' => $account->email, 'email_verified' => true],
        ]);
    }

    /**
     * Kirim ulang email verifikasi.
     *
     * Maksimal 3 kali per jam. Email yang sudah terverifikasi tidak dikirimi lagi.
     */
    public function resendVerification(Request $request): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();

        if ($account->email === null) {
            throw new CustomerAccountException('EMAIL_BELUM_ADA', 'Akun ini belum punya email.');
        }

        if ($account->email_verified_at !== null) {
            return response()->json(['message' => 'Email sudah terverifikasi.']);
        }

        $key = "customer-verify-email:{$account->id}";

        if (RateLimiter::tooManyAttempts($key, 3)) {
            $retry = RateLimiter::availableIn($key);

            throw new CustomerAccountException(
                'TERLALU_BANYAK_PERMINTAAN',
                'Email verifikasi sudah dikirim beberapa kali. Coba lagi nanti.',
                429,
                ['retry_after' => $retry],
                ['Retry-After' => (string) $retry],
            );
        }

        RateLimiter::hit($key, 3600);
        $this->accounts->sendVerificationEmail($account);

        return response()->json(['message' => 'Email verifikasi dikirim.']);
    }

    /**
     * Lupa kata sandi.
     *
     * Selalu 200, email terdaftar atau tidak. Tautan reset ke `/akun/reset-sandi?token=…&email=…` di toko
     * online, berlaku 60 menit.
     *
     * @unauthenticated
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:150']]);

        // Hasilnya (tidak terdaftar, terlalu sering, terkirim) sengaja tidak dibedakan.
        rescue(fn () => Password::broker('customer_accounts')->sendResetLink(['email' => mb_strtolower(trim($data['email']))]));

        return response()->json([
            'message' => 'Kalau email itu terdaftar, tautan untuk mengatur ulang kata sandi sudah dikirim.',
        ]);
    }

    /**
     * Atur ulang kata sandi.
     *
     * Dari tautan email. Mencabut semua token lama milik akun, dan menandai email terverifikasi. Token salah
     * atau kedaluwarsa → 422 `TOKEN_RESET_TIDAK_VALID`.
     *
     * @unauthenticated
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:150'],
            'token' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
        ]);

        $status = Password::broker('customer_accounts')->reset(
            [
                'email' => mb_strtolower(trim($data['email'])),
                'token' => $data['token'],
                'password' => $data['password'],
                'password_confirmation' => $data['password'],
            ],
            function (CustomerAccount $account, string $password): void {
                DB::transaction(function () use ($account, $password): void {
                    $account->password = $password;
                    // Tautan reset dikirim ke email itu, jadi email terbukti milik pelanggan.
                    $account->email_verified_at ??= now();
                    $account->save();
                    $this->accounts->revokeTokens($account);
                });
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw new CustomerAccountException('TOKEN_RESET_TIDAK_VALID', 'Tautan reset kata sandi tidak valid atau sudah kedaluwarsa. Minta tautan baru.');
        }

        return response()->json(['message' => 'Kata sandi berhasil diubah. Silakan masuk.']);
    }
}
