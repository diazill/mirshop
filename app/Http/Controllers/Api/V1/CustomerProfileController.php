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
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** Profil dan cara masuk akun toko online. Semua endpoint memakai token akun pelanggan. */
#[Group('Akun pelanggan: profil', 'Profil, cara masuk, dan hapus akun toko online', weight: 7)]
class CustomerProfileController extends Controller
{
    public function __construct(
        private readonly CustomerAccountService $accounts,
        private readonly OtpService $otp,
    ) {
    }

    /**
     * Data akun.
     *
     * `is_member` = admin sudah menautkan akun ke Pelanggan toko.
     */
    public function show(Request $request): JsonResponse
    {
        return $this->account($request->user());
    }

    /**
     * Ubah nama.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:100']]);

        $account = $request->user();
        $account->update(['name' => $data['name']]);

        return $this->account($account);
    }

    /**
     * Tautkan akun Google.
     *
     * Ditolak bila akun Google itu sudah tertaut ke akun lain (422 `GOOGLE_SUDAH_TERTAUT`).
     */
    public function linkGoogle(Request $request, GoogleTokenVerifier $verifier): JsonResponse
    {
        $data = $request->validate(['id_token' => ['required', 'string', 'max:4096']]);

        $account = $request->user();
        $this->accounts->linkGoogle($account, $verifier->verify($data['id_token']));

        return $this->account($account);
    }

    /**
     * Lepas akun Google.
     *
     * Ditolak bila itu satu-satunya cara masuk (422 `CARA_MASUK_TERAKHIR`).
     */
    public function unlinkGoogle(Request $request): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();

        if ($account->google_id !== null) {
            $account->google_id = null;
            $this->accounts->ensureStillHasLoginMethod($account);
            $account->save();
        }

        return $this->account($account);
    }

    /**
     * Kirim OTP untuk menambah atau mengganti nomor HP.
     *
     * Nomor yang sudah dipakai akun lain → 422 `HP_SUDAH_TERDAFTAR`. Batas permintaan sama dengan OTP masuk.
     */
    public function requestPhone(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:25', PhoneNumber::rule()]]);

        $account = $request->user();
        $phone = $this->assertPhoneAvailable($account, $data['phone']);

        $this->otp->send($phone, CustomerOtp::PURPOSE_CHANGE_PHONE, $account, ClientIp::of($request));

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
     * Simpan nomor HP setelah verifikasi OTP.
     *
     * Nomor disimpan sebagai terverifikasi dan bisa dipakai untuk masuk dengan OTP.
     */
    public function verifyPhone(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:25', PhoneNumber::rule()],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        /** @var CustomerAccount $account */
        $account = $request->user();
        $phone = $this->assertPhoneAvailable($account, $data['phone']);
        $otp = $this->otp->check($phone, CustomerOtp::PURPOSE_CHANGE_PHONE, $data['code'], $account);

        try {
            DB::transaction(function () use ($account, $otp, $phone): void {
                $this->otp->consume($otp);
                $account->update(['phone' => $phone, 'phone_verified_at' => now()]);
            });
        } catch (UniqueConstraintViolationException) {
            throw CustomerAccountException::phoneTaken();
        }

        $this->accounts->linkCustomerByVerifiedPhone($account);

        return $this->account($account);
    }

    /**
     * Ganti email.
     *
     * Wajib `current_password` bila akun punya kata sandi. Email baru belum terverifikasi; email verifikasi
     * dikirim ke alamat baru. Email yang dipakai akun lain → 422 `EMAIL_SUDAH_TERDAFTAR`.
     */
    public function updateEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:150'],
            'current_password' => ['nullable', 'string', 'max:100'],
        ]);

        /** @var CustomerAccount $account */
        $account = $request->user();
        $this->accounts->assertCurrentPassword($account, $data['current_password'] ?? null);

        $email = mb_strtolower(trim($data['email']));

        if ($email === $account->email) {
            return $this->account($account);
        }

        if (CustomerAccount::findByEmail($email)) {
            throw CustomerAccountException::emailTaken();
        }

        try {
            $account->update(['email' => $email, 'email_verified_at' => null]);
        } catch (UniqueConstraintViolationException) {
            throw CustomerAccountException::emailTaken();
        }

        $this->accounts->sendVerificationEmail($account);

        return $this->account($account);
    }

    /**
     * Buat atau ganti kata sandi.
     *
     * `current_password` wajib bila akun sudah punya kata sandi. Semua token lain dicabut, kecuali token yang
     * sedang dipakai. Tanpa email, kata sandi belum bisa dipakai untuk masuk.
     */
    public function updatePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['nullable', 'string', 'max:100'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
        ]);

        /** @var CustomerAccount $account */
        $account = $request->user();
        $this->accounts->assertCurrentPassword($account, $data['current_password'] ?? null);

        $current = $account->currentAccessToken();

        DB::transaction(function () use ($account, $data, $current): void {
            $account->update(['password' => $data['password']]);
            $this->accounts->revokeTokens($account, $current instanceof PersonalAccessToken ? $current : null);
        });

        return $this->account($account);
    }

    /**
     * Kirim OTP untuk menghapus akun.
     *
     * Ke nomor HP akun yang sudah terverifikasi. Dipakai akun tanpa kata sandi; kirim kodenya sebagai `otp_code`
     * ke `DELETE /customer/me`. Masih ada pesanan berjalan → 409 `PESANAN_MASIH_BERJALAN`.
     */
    public function requestDeleteOtp(Request $request): JsonResponse
    {
        /** @var CustomerAccount $account */
        $account = $request->user();

        if ($account->phone === null || $account->phone_verified_at === null) {
            throw new CustomerAccountException('HP_BELUM_TERVERIFIKASI', 'Akun ini belum punya nomor HP terverifikasi.');
        }

        $this->accounts->assertNoOrdersInProgress($account);
        $this->otp->send($account->phone, CustomerOtp::PURPOSE_DELETE_ACCOUNT, $account, ClientIp::of($request));

        return response()->json([
            'message' => 'Kode dikirim lewat WhatsApp.',
            'data' => [
                'phone' => $account->phone,
                'expires_in' => CustomerOtp::TTL_MINUTES * 60,
                'resend_in' => OtpService::RESEND_SECONDS,
            ],
        ]);
    }

    /**
     * Hapus akun.
     *
     * Konfirmasi dengan salah satu: `current_password` (wajib bila akun punya kata sandi), `otp_code` (dari
     * `POST /customer/me/delete-otp`), atau `id_token` Google milik akun ini. Semua token, alamat, dan keranjang
     * langsung dihapus, dan data pribadi di akun dikosongkan (tidak bisa dikembalikan). Pesanan lama tetap disimpan
     * toko untuk pembukuan. Email dan nomor HP bisa dipakai mendaftar lagi.
     *
     * Masih ada pesanan yang belum selesai atau batal → 409 `PESANAN_MASIH_BERJALAN`, nomor pesanannya di `details.orders`.
     */
    public function destroy(Request $request, GoogleTokenVerifier $verifier): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['nullable', 'string', 'max:100'],
            'otp_code' => ['nullable', 'string', 'regex:/^\d{6}$/'],
            'id_token' => ['nullable', 'string', 'max:4096'],
        ]);

        /** @var CustomerAccount $account */
        $account = $request->user();
        $otp = null;

        if ($account->hasPassword()) {
            $this->accounts->assertCurrentPassword($account, $data['current_password'] ?? null);
        } elseif (filled($data['otp_code'] ?? null) && $account->phone !== null) {
            $otp = $this->otp->check($account->phone, CustomerOtp::PURPOSE_DELETE_ACCOUNT, $data['otp_code'], $account);
        } elseif (filled($data['id_token'] ?? null) && $account->google_id !== null) {
            if ($verifier->verify($data['id_token'])->sub !== $account->google_id) {
                throw CustomerAccountException::invalidGoogleToken();
            }
        } else {
            throw ValidationException::withMessages([
                'otp_code' => 'Konfirmasi dengan kode OTP atau akun Google untuk menghapus akun.',
            ]);
        }

        DB::transaction(function () use ($account, $otp): void {
            if ($otp) {
                $this->otp->consume($otp);
            }

            $this->accounts->delete($account);
        });

        return response()->json(['message' => 'Akun sudah dihapus.']);
    }

    private function account(CustomerAccount $account): JsonResponse
    {
        return response()->json(['data' => $account->refresh()->toApi()]);
    }

    /** @return string nomor baku 628xxx */
    private function assertPhoneAvailable(CustomerAccount $account, string $input): string
    {
        $phone = PhoneNumber::normalize($input);

        if (CustomerAccount::query()->where('phone', $phone)->whereKeyNot($account->id)->exists()) {
            throw CustomerAccountException::phoneTaken();
        }

        return $phone;
    }
}
