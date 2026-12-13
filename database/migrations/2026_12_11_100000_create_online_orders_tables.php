<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pesanan toko online (checkout dari akun pelanggan).
 * - delivery_areas: area antar dan ongkirnya, diatur owner. Pesanan menyalin nama dan ongkir area.
 * - orders: satu pesanan. Data pembeli, alamat, harga, dan ongkir disalin saat checkout supaya pesanan
 *   lama tetap benar walau produk/alamat/area diubah. Stok baru dikurangi saat pesanan diproses
 *   (stock_deducted_at), dan dikembalikan bila pesanan yang sudah diproses dibatalkan.
 * - order_items: item pesanan, dalam satuan dasar produk.
 * - order_status_histories: riwayat status lengkap (siapa, kapan, catatan).
 * - notifications: notifikasi lonceng di dashboard (pesanan baru, bukti transfer masuk).
 */
return new class extends Migration
{
    private const TABLES = ['delivery_areas', 'orders', 'order_items', 'order_status_histories', 'notifications'];

    public function up(): void
    {
        Schema::create('delivery_areas', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('description', 300)->nullable();
            $table->unsignedInteger('fee');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 30)->nullable()->unique();
            $table->string('status', 30);

            $table->foreignId('customer_account_id')->nullable()->constrained('customer_accounts')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 100);
            $table->string('customer_phone', 20);   // 628xxx, kontak pesanan
            $table->string('customer_email', 150)->nullable();

            $table->string('delivery_method', 10);  // antar | ambil
            $table->foreignId('delivery_area_id')->nullable()->constrained('delivery_areas')->nullOnDelete();
            $table->string('delivery_area_name', 100)->nullable();
            $table->string('recipient_name', 100)->nullable();
            $table->string('recipient_phone', 20)->nullable();
            $table->string('address_line', 500)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('address_notes', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $table->unsignedBigInteger('subtotal');
            $table->unsignedInteger('delivery_fee')->default(0);
            $table->unsignedBigInteger('total');

            $table->string('payment_method', 20);   // transfer | qris | bayar_di_tempat
            $table->timestamp('payment_due_at')->nullable();
            $table->string('payment_proof_path', 300)->nullable();
            $table->timestamp('payment_proof_uploaded_at')->nullable();
            $table->string('payment_rejection_reason', 300)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('payment_verified_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('customer_notes', 500)->nullable();
            $table->text('internal_notes')->nullable();
            $table->string('shipping_note', 300)->nullable(); // kurir / nomor resi / catatan antar

            $table->timestamp('stock_deducted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();

            $table->string('idempotency_key', 100)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['customer_account_id', 'created_at']);
            $table->index('payment_due_at');
            $table->unique(['customer_account_id', 'idempotency_key']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->string('title', 255);
            $table->string('unit_name', 50)->nullable();
            $table->decimal('qty', 12, 3);
            $table->unsignedInteger('price');                 // per satuan, saat checkout
            $table->unsignedInteger('cost_price_at_time')->default(0);
            $table->unsignedBigInteger('subtotal');
            $table->timestamps();
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('actor', 20);                       // pelanggan | staf | sistem
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 100)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['order_id', 'id']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->json('data'); // json: lonceng Filament memakai data->>'format' (PostgreSQL)
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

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
