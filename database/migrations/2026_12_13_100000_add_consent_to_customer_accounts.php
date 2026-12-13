<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bukti persetujuan saat daftar akun toko online (UU PDP): kapan dan versi dokumen mana yang disetujui, serta
 * kapan usia dikonfirmasi. Null = akun lama, atau toko online belum mengirim datanya. Tanggal lahir tidak disimpan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_accounts', function (Blueprint $table) {
            $table->timestamp('terms_accepted_at')->nullable();
            $table->string('terms_version', 20)->nullable(); // tanggal berlaku dokumen, mis. 2026-12-11
            $table->timestamp('age_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customer_accounts', function (Blueprint $table) {
            $table->dropColumn(['terms_accepted_at', 'terms_version', 'age_confirmed_at']);
        });
    }
};
