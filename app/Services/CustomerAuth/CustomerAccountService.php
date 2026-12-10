<?php

namespace App\Services\CustomerAuth;

use App\Exceptions\CustomerAccountException;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Notifications\CustomerVerifyEmail;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class CustomerAccountService
{
    /** Token baru (30 hari) + bentuk respons login/daftar. */
    public function issueToken(CustomerAccount $account, bool $isNew = false): array
    {
        if (! $account->is_active) {
            throw CustomerAccountException::inactive();
        }

        $token = $account->createToken(CustomerAccount::TOKEN_NAME, ['customer'], now()->addDays(CustomerAccount::TOKEN_DAYS));
        $account->forceFill(['last_login_at' => now()])->saveQuietly();

        return [
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'account' => $account->toApi(),
            'is_new' => $isNew,
        ];
    }

    /**
     * Masuk dengan Google, urutan pencocokan:
     * 1. google_id sama → masuk.
     * 2. email sama dan sudah terverifikasi → tautkan google_id, masuk.
     * 3. email sama tapi belum terverifikasi → EMAIL_PERLU_MASUK_DULU (cegah pengambilalihan akun).
     * 4. belum ada → akun baru dengan email terverifikasi.
     *
     * @return array{0: CustomerAccount, 1: bool} [akun, akun baru?]
     */
    public function findOrCreateFromGoogle(GoogleIdentity $google): array
    {
        if ($account = CustomerAccount::query()->where('google_id', $google->sub)->first()) {
            return [$account, false];
        }

        if ($account = CustomerAccount::findByEmail($google->email)) {
            if ($account->email_verified_at === null) {
                throw CustomerAccountException::emailNeedsLogin();
            }

            if ($account->google_id !== null) {
                throw CustomerAccountException::emailTaken();
            }

            $account->update(['google_id' => $google->sub]);

            return [$account, false];
        }

        try {
            $account = CustomerAccount::query()->create([
                'name' => Str::limit(trim((string) $google->name) ?: Str::before($google->email, '@'), 100, ''),
                'email' => $google->email,
                'email_verified_at' => now(),
                'google_id' => $google->sub,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Dua klik bersamaan: akun sudah dibuat request lain.
            return $this->findOrCreateFromGoogle($google);
        }

        return [$account, true];
    }

    /** Hubungkan akun Google dari halaman profil. */
    public function linkGoogle(CustomerAccount $account, GoogleIdentity $google): void
    {
        if ($account->google_id === $google->sub) {
            return;
        }

        if (CustomerAccount::query()->where('google_id', $google->sub)->whereKeyNot($account->id)->exists()) {
            throw CustomerAccountException::googleTaken();
        }

        $account->google_id = $google->sub;

        // Email akun sama dengan email Google: Google sudah membuktikan kepemilikannya.
        if ($account->email === $google->email && $account->email_verified_at === null) {
            $account->email_verified_at = now();
        }

        $account->save();
    }

    /** Aksi sensitif di profil: wajib kata sandi saat ini bila akun punya kata sandi. */
    public function assertCurrentPassword(CustomerAccount $account, ?string $password): void
    {
        if ($account->hasPassword() && (blank($password) || ! Hash::check($password, $account->password))) {
            throw ValidationException::withMessages(['current_password' => 'Kata sandi saat ini salah.']);
        }
    }

    /** Lepas cara masuk, tapi akun tidak boleh dibiarkan tanpa cara masuk yang masih berfungsi. */
    public function ensureStillHasLoginMethod(CustomerAccount $account): void
    {
        if ($account->loginMethodCount() < 1) {
            throw CustomerAccountException::lastLoginMethod();
        }
    }

    /**
     * Tautkan otomatis ke Pelanggan toko yang nomor HP-nya sama dengan nomor akun yang sudah terverifikasi OTP.
     * Hanya bila akun belum tertaut, Pelanggan itu aktif, dan belum tertaut ke akun online lain; selain itu admin
     * menautkan manual. Nomor Pelanggan unik, jadi paling banyak satu yang cocok. Tercatat di audit log (customer_id).
     */
    public function linkCustomerByVerifiedPhone(CustomerAccount $account): bool
    {
        if ($account->customer_id !== null || $account->phone === null || $account->phone_verified_at === null) {
            return false;
        }

        $customer = Customer::findByPhone($account->phone);

        if (! $customer || ! $customer->is_active || $customer->onlineAccounts()->whereKeyNot($account->id)->exists()) {
            return false;
        }

        $account->forceFill(['customer_id' => $customer->id])->save();

        return true;
    }

    /** Cabut semua token akun, kecuali (opsional) token yang sedang dipakai. */
    public function revokeTokens(CustomerAccount $account, ?PersonalAccessToken $except = null): void
    {
        $account->tokens()->when($except, fn ($q) => $q->whereKeyNot($except->getKey()))->delete();
    }

    public function setActive(CustomerAccount $account, bool $active): void
    {
        DB::transaction(function () use ($account, $active): void {
            $account->update(['is_active' => $active]);

            if (! $active) {
                $this->revokeTokens($account);
            }
        });
    }

    /**
     * Hapus akun (soft delete) atas permintaan pelanggan. Token, alamat, keranjang, dan OTP langsung dihapus;
     * data akun disimpan sesuai kebijakan retensi lalu dihapus permanen.
     */
    public function delete(CustomerAccount $account): void
    {
        DB::transaction(function () use ($account): void {
            $this->revokeTokens($account);
            $account->addresses()->delete();
            $account->cartItems()->delete();
            DB::table('customer_otps')->where('customer_account_id', $account->id)->delete();
            $account->delete();
        });
    }

    /** Email verifikasi. Gagal kirim tidak menggagalkan pendaftaran; pelanggan bisa minta kirim ulang. */
    public function sendVerificationEmail(CustomerAccount $account): bool
    {
        if ($account->email === null) {
            return false;
        }

        try {
            $account->notify(new CustomerVerifyEmail());

            return true;
        } catch (Throwable $e) {
            Log::error("Email verifikasi gagal dikirim ke akun #{$account->id}: " . $e->getMessage());

            return false;
        }
    }
}
