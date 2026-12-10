<?php

namespace App\Console\Commands;

use App\Models\CustomerAccount;
use App\Services\CustomerAuth\CustomerAccountService;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Buat (atau perbarui) akun toko online untuk dites sendiri: email dan nomor HP langsung terverifikasi,
 * lalu cetak token Bearer siap pakai untuk endpoint /api/v1/customer/*.
 * Menjalankan ulang dengan email yang sama memperbarui akun itu (kata sandi, nama, HP), tidak membuat akun baru.
 */
class CreateTestCustomerAccount extends Command
{
    use ConfirmableTrait;

    protected $signature = 'customer-accounts:test
        {email=pelanggan.tes@example.com : Email akun tes}
        {--password= : Kata sandi (kosong = dibuat acak dan ditampilkan)}
        {--name=Pelanggan Tes : Nama akun}
        {--phone= : Nomor HP (08…/62…), langsung dianggap terverifikasi untuk tes login OTP}
        {--no-token : Jangan buat token}
        {--force : Jalankan di produksi tanpa konfirmasi}';

    protected $description = 'Buat atau perbarui akun pelanggan toko online untuk dites sendiri';

    public function handle(CustomerAccountService $accounts): int
    {
        if (! $this->confirmToProceed('Aplikasi berjalan di produksi. Akun tes akan dibuat di database asli.')) {
            return self::FAILURE;
        }

        $email = mb_strtolower(trim((string) $this->argument('email')));
        $password = (string) ($this->option('password') ?: Str::password(12, symbols: false));
        $phone = null;

        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'name' => $this->option('name')],
            ['email' => ['required', 'email'], 'password' => ['min:8'], 'name' => ['required', 'string', 'min:2', 'max:100']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        if (filled($this->option('phone'))) {
            $phone = PhoneNumber::normalize((string) $this->option('phone'));

            if ($phone === null) {
                $this->error('Nomor HP tidak valid. Contoh: 081234567890.');

                return self::FAILURE;
            }
        }

        $account = CustomerAccount::findByEmail($email) ?? new CustomerAccount(['email' => $email]);

        if ($phone !== null && CustomerAccount::query()->where('phone', $phone)->whereKeyNot($account->id)->exists()) {
            $this->error("Nomor {$phone} sudah dipakai akun lain.");

            return self::FAILURE;
        }

        $isNew = ! $account->exists;

        $account->fill([
            'name' => $this->option('name'),
            'password' => $password,
            'email_verified_at' => $account->email_verified_at ?? now(),
            'is_active' => true,
        ]);

        if ($phone !== null) {
            $account->fill(['phone' => $phone, 'phone_verified_at' => now()]);
        }

        $account->save();

        $this->info(($isNew ? 'Akun tes dibuat' : 'Akun tes diperbarui') . " (id {$account->id}).");

        if ($accounts->linkCustomerByVerifiedPhone($account)) {
            $this->info("Nomor HP cocok dengan Pelanggan toko #{$account->customer_id}: akun ditautkan otomatis.");
        }
        $this->table(['Kolom', 'Nilai'], array_filter([
            ['Email', $account->email],
            ['Kata sandi', $password],
            $account->phone ? ['Nomor HP', $account->phone] : null,
        ]));

        if (! $this->option('no-token')) {
            $login = $accounts->issueToken($account);
            $this->line('Token (berlaku sampai ' . $login['expires_at'] . '):');
            $this->line($login['token']);
            $this->line('Pakai sebagai header: Authorization: Bearer <token>');
        }

        return self::SUCCESS;
    }
}
