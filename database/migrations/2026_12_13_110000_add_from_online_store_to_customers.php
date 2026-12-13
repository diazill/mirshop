<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda Pelanggan toko yang dibuat otomatis dari pesanan online. Datanya berasal dari akun pembeli, jadi ikut
 * dikosongkan saat akun dihapus (bila tidak punya nota kasir). Yang dibuat kasir/admin tidak pernah ikut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('from_online_store')->default(false);
        });

        // Yang sudah terlanjur dibuat sebelum kolom ini ada dikenali dari catatan bawaannya.
        DB::table('customers')
            ->whereNull('created_by')
            ->where('notes', 'like', 'Dari toko online (pesanan ORD-%')
            ->update(['from_online_store' => true]);
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('from_online_store');
        });
    }
};
