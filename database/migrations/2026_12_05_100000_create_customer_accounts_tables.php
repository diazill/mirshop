<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Akun pelanggan toko online (tahap 3), terpisah dari users (staf) dan customers (pelanggan toko dari kasir).
 * - customer_accounts: login lewat email + kata sandi, Google, atau nomor HP + OTP WhatsApp.
 *   customer_id diisi admin dari dashboard, atau otomatis bila nomor HP terverifikasi sama dengan Pelanggan toko.
 * - customer_addresses: buku alamat, maksimal 10 per akun.
 * - customer_cart_items: keranjang tersimpan, satu baris per (akun, produk). Harga tidak disimpan.
 * - customer_otps: kode OTP dalam bentuk hash, berlaku 5 menit, maksimal 5 percobaan.
 * - customer_password_reset_tokens: token reset kata sandi, terpisah dari milik staf.
 */
return new class extends Migration
{
    private const TABLES = [
        'customer_accounts',
        'customer_addresses',
        'customer_cart_items',
        'customer_otps',
        'customer_password_reset_tokens',
    ];

    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('email', 150)->nullable();          // huruf kecil
            $table->timestamp('email_verified_at')->nullable();
            $table->string('phone', 20)->nullable();           // 628xxx, hanya angka
            $table->timestamp('phone_verified_at')->nullable(); // hanya lewat OTP
            $table->string('password')->nullable();           // null: akun Google/OTP saja
            $table->string('google_id', 64)->nullable();       // `sub` dari token Google
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();

            $table->index('customer_id');
            $table->index('created_at');
        });

        // Unik di antara akun yang belum dihapus: email/HP akun yang sudah dihapus boleh dipakai daftar lagi.
        foreach (['email', 'phone', 'google_id'] as $column) {
            DB::statement("CREATE UNIQUE INDEX customer_accounts_{$column}_unique ON customer_accounts ({$column}) WHERE {$column} IS NOT NULL AND deleted_at IS NULL");
        }

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained('customer_accounts')->cascadeOnDelete();
            $table->string('label', 50);
            $table->string('recipient_name', 100);
            $table->string('phone', 20);
            $table->string('address_line', 500);
            $table->string('district', 100)->nullable();
            $table->string('city', 100);
            $table->string('province', 100)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('notes', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->index(['customer_account_id', 'is_default']);
        });

        Schema::create('customer_cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained('customer_accounts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // Disiapkan untuk memilih satuan di masa depan; belum dipakai.
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->unsignedSmallInteger('quantity');
            $table->timestamps();

            $table->unique(['customer_account_id', 'product_id']);
        });

        Schema::create('customer_otps', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            $table->string('code_hash');
            $table->string('purpose', 20); // login, ganti_hp, hapus_akun
            // Untuk ganti_hp: kode hanya berlaku untuk akun yang memintanya.
            $table->foreignId('customer_account_id')->nullable()->constrained('customer_accounts')->cascadeOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['phone', 'purpose']);
            $table->index('expires_at');
        });

        Schema::create('customer_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        // Supabase: tutup akses langsung lewat kunci anon (data pribadi). Sama seperti tabel lain.
        if (DB::getDriverName() === 'pgsql') {
            foreach (self::TABLES as $table) {
                DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
