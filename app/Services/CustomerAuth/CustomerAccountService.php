<?php

namespace App\Services\CustomerAuth;

use App\Enums\OrderStatus;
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
     * Hapus akun atas permintaan pelanggan. Token, alamat, keranjang, dan OTP dihapus, data pribadi di baris akun
     * dikosongkan, lalu akun di-soft delete. Barisnya tetap ada supaya pesanan lama masih punya rujukan.
     *
     * Pengosongan harus sebelum delete(): audit log `deleted` memakai nama dan email dari model ini.
     *
     * @throws CustomerAccountException PESANAN_MASIH_BERJALAN
     */
    public function delete(CustomerAccount $account): void
    {
        DB::transaction(function () use ($account): void {
            // Kunci baris akun (checkout juga menguncinya) supaya tidak ada pesanan baru masuk di antara cek dan hapus.
            CustomerAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            $this->assertNoOrdersInProgress($account);

            $this->revokeTokens($account);
            $account->addresses()->delete();
            $account->cartItems()->delete();
            $this->scrub($account);
            $account->delete();
        });
    }

    /** Pembeli kehilangan akses ke pesanannya bila akun dihapus, jadi pesanan harus selesai atau batal dulu. */
    public function assertNoOrdersInProgress(CustomerAccount $account): void
    {
        $open = $account->orders()
            ->whereNotIn('status', [OrderStatus::Completed, OrderStatus::Cancelled])
            ->orderBy('id')
            ->pluck('order_no')
            ->all();

        if ($open !== []) {
            throw CustomerAccountException::ordersInProgress($open);
        }
    }

    /** Kosongkan data pribadi akun yang sudah terhapus. False bila akun itu masih aktif atau sudah kosong. */
    public function scrubDeleted(int $accountId): bool
    {
        return DB::transaction(function () use ($accountId): bool {
            $account = CustomerAccount::query()->deletedWithPersonalData()->lockForUpdate()->find($accountId);

            if (! $account) {
                return false;
            }

            $this->scrub($account);

            return true;
        });
    }

    /** Dipanggil di dalam transaksi. saveQuietly: event `updated` akan menyalin email dan HP lama ke audit log. */
    private function scrub(CustomerAccount $account): void
    {
        $email = $account->email;
        $phone = $account->phone;
        $others = fn () => CustomerAccount::query()->whereKeyNot($account->id);

        DB::table('customer_otps')->where('customer_account_id', $account->id)->delete();

        // OTP login dan token reset hanya dikenali dari nomor/email. Lewati bila sudah dipakai akun lain yang aktif.
        if ($phone !== null && ! $others()->where('phone', $phone)->exists()) {
            DB::table('customer_otps')->where('phone', $phone)->delete();
        }

        if ($email !== null && ! $others()->where('email', $email)->exists()) {
            DB::table('customer_password_reset_tokens')->where('email', $email)->delete();
        }

        $this->scrubOnlineCustomers($account);

        $account->forceFill(
            ['name' => CustomerAccount::DELETED_NAME, 'is_active' => false]
            + array_fill_keys(CustomerAccount::PERSONAL_FIELDS, null)
        )->saveQuietly();
    }

    /**
     * Pelanggan toko yang dibuat otomatis dari pesanan akun ini ikut dikosongkan dan dihapus. Dibiarkan bila dibuat
     * kasir/admin, sudah punya nota kasir, atau masih dipakai akun lain. Dicari juga lewat pesanan, karena admin bisa
     * sudah mengubah tautan akunnya.
     */
    private function scrubOnlineCustomers(CustomerAccount $account): void
    {
        $ids = $account->orders()->whereNotNull('customer_id')->pluck('customer_id')->push($account->customer_id)->filter()->unique();

        Customer::withTrashed()
            ->whereKey($ids->all())
            ->where('from_online_store', true)
            ->whereDoesntHave('transactions')
            ->whereDoesntHave('onlineAccounts', fn ($q) => $q->whereKeyNot($account->id))
            ->lockForUpdate()
            ->get()
            ->each(function (Customer $customer): void {
                // Diam-diam dulu, baru delete(): nama lama tidak tersalin ke audit log.
                $customer->forceFill([
                    'name' => Customer::DELETED_NAME,
                    'phone' => null,
                    'address' => null,
                    'notes' => null,
                    'is_active' => false,
                ])->saveQuietly();

                if (! $customer->trashed()) {
                    $customer->delete(); // soft delete: HP kasir ikut menghapusnya saat sinkron
                }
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
