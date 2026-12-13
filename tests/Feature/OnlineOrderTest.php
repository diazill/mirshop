<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Enums\OrderStatus;
use App\Filament\Pages\StoreSettings;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerAddress;
use App\Models\DeliveryArea;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\OrderStatusChanged;
use App\Services\CustomerAuth\CustomerAccountService;
use App\Services\OrderService;
use App\Services\StockService;
use App\Support\OrderSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\TestCase;

/** Pesanan toko online: checkout, bukti bayar, proses oleh staf, stok, dan pembatalan. */
class OnlineOrderTest extends TestCase
{
    use RefreshDatabase;

    private Product $feed;
    private Product $catFood;
    private CustomerAccount $account;
    private CustomerAddress $address;
    private DeliveryArea $area;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('s3');

        $this->owner = User::query()->create([
            'name' => 'Pak Owner', 'email' => 'owner@example.test', 'password' => 'password', 'role' => 'owner', 'is_active' => true,
        ]);

        $this->feed = Product::query()->create(['title' => 'Pakan Ayam 1 kg', 'price' => 12000, 'cost_price' => 10000, 'weight_gram' => 1000, 'is_active' => true]);
        $this->feed->units()->create(['unit_id' => $this->unitId('BKS'), 'is_base' => true]);
        $this->catFood = Product::query()->create(['title' => 'Makanan Kucing', 'price' => 25000, 'cost_price' => 20000, 'weight_gram' => 1000, 'is_active' => true]);
        $this->catFood->units()->create(['unit_id' => $this->unitId('BKS'), 'is_base' => true]);

        $this->actingAs($this->owner);
        app(StockService::class)->increase($this->feed, 10, MovementType::Purchase);
        app(StockService::class)->increase($this->catFood, 5, MovementType::Purchase);

        $this->account = CustomerAccount::query()->create([
            'name' => 'Budi', 'email' => 'budi@example.com', 'email_verified_at' => now(), 'password' => 'rahasia123',
        ]);
        $this->address = $this->account->addresses()->create([
            'label' => 'Rumah', 'recipient_name' => 'Budi', 'phone' => '6281234567890', 'address_line' => 'Jl. Mawar 1',
            'city' => 'Lampung Barat', 'is_default' => true,
        ]);
        $this->area = DeliveryArea::query()->create(['name' => 'Sumberjaya', 'fee' => 10000]);

        OrderSettings::save([
            'orders_enabled' => true,
            'order_delivery_enabled' => true,
            'order_pickup_enabled' => true,
            'order_pay_on_delivery_enabled' => true,
            'order_payment_hours' => 24,
            'payment_bank_accounts' => [['bank' => 'BRI', 'account_number' => '1234567890', 'account_name' => 'Toko MIR']],
        ]);

        Sanctum::actingAs($this->account);
    }

    // --- Checkout --------------------------------------------------------------------------------

    public function test_checkout_options_follow_store_settings(): void
    {
        $this->getJson('/api/v1/customer/checkout/options')
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.payment_hours', 24)
            ->assertJsonPath('data.delivery_methods.0.value', 'antar')
            ->assertJsonPath('data.delivery_methods.1.value', 'ambil')
            ->assertJsonPath('data.delivery_areas.0.name', 'Sumberjaya')
            ->assertJsonPath('data.delivery_areas.0.fee', 10000)
            // QRIS belum ada gambarnya → tidak ditawarkan.
            ->assertJsonPath('data.payment_methods.0.value', 'transfer')
            ->assertJsonPath('data.payment_methods.0.instructions.bank_accounts.0.account_number', '1234567890')
            ->assertJsonPath('data.payment_methods.1.value', 'bayar_di_tempat')
            ->assertJsonCount(2, 'data.payment_methods');

        OrderSettings::save(['orders_enabled' => false]);

        $this->getJson('/api/v1/customer/checkout/options')->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_preview_reports_totals_and_problems_without_creating_an_order(): void
    {
        OrderSettings::save(['order_min_amount' => 100000]);

        $this->postJson('/api/v1/customer/checkout/preview', [
            'items' => [['product_id' => $this->feed->id, 'quantity' => 2], ['product_id' => $this->catFood->id, 'quantity' => 6]],
            'delivery_method' => 'antar',
            'delivery_area_id' => $this->area->id,
        ])->assertOk()
            ->assertJsonPath('data.items.0.price', 12000)
            ->assertJsonPath('data.items.0.subtotal', 24000)
            ->assertJsonPath('data.items.0.available', true)
            ->assertJsonPath('data.items.1.available', false)
            ->assertJsonPath('data.items.1.reason', 'stok_kurang')
            ->assertJsonPath('data.subtotal', 24000)
            ->assertJsonPath('data.delivery_fee', 10000)
            ->assertJsonPath('data.total', 34000)
            ->assertJsonPath('data.problems.0.code', 'STOK_TIDAK_CUKUP')
            ->assertJsonPath('data.problems.1.code', 'MINIMAL_BELANJA')
            ->assertJsonMissingPath('data.items.0.product.current_stock');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_create_transfer_delivery_order_is_idempotent_and_clears_ordered_cart_items(): void
    {
        $this->account->cartItems()->create(['product_id' => $this->feed->id, 'quantity' => 2]);
        $this->account->cartItems()->create(['product_id' => $this->catFood->id, 'quantity' => 1]);

        $body = $this->deliveryBody(['expected_total' => 34000, 'notes' => 'Taruh di teras']);

        $response = $this->postOrder($body, 'key-1')
            ->assertCreated()
            ->assertJsonPath('data.status', 'menunggu_pembayaran')
            ->assertJsonPath('data.status_label', 'Menunggu pembayaran')
            ->assertJsonPath('data.subtotal', 24000)
            ->assertJsonPath('data.delivery_fee', 10000)
            ->assertJsonPath('data.total', 34000)
            ->assertJsonPath('data.items.0.title', 'Pakan Ayam 1 kg')
            ->assertJsonPath('data.items.0.quantity', 2)
            ->assertJsonPath('data.delivery.area', 'Sumberjaya')
            ->assertJsonPath('data.delivery.address.address_line', 'Jl. Mawar 1')
            ->assertJsonPath('data.payment.instructions.bank_accounts.0.bank', 'BRI')
            ->assertJsonPath('data.can_cancel', true)
            ->assertJsonPath('data.can_upload_proof', true)
            ->assertJsonPath('data.timeline.0.status', 'menunggu_pembayaran')
            ->assertJsonPath('data.notes', 'Taruh di teras')
            ->assertJsonMissingPath('data.internal_notes');

        $this->assertMatchesRegularExpression('/^ORD-\d{8}-\d{6}$/', $response->json('data.order_no'));
        $this->assertEqualsWithDelta(now()->addHours(24)->getTimestamp(), strtotime($response->json('data.payment.due_at')), 5);

        // Stok belum berkurang sebelum pesanan diproses.
        $this->assertSame('10.000', $this->feed->refresh()->current_stock);
        // Hanya produk yang dipesan keluar dari keranjang.
        $this->assertSame([$this->catFood->id], $this->account->cartItems()->pluck('product_id')->all());
        // Owner mendapat notifikasi lonceng.
        $this->assertSame(1, $this->owner->notifications()->count());

        $this->postOrder($body, 'key-1')->assertOk()->assertJsonPath('data.id', $response->json('data.id'));
        $this->postOrder($this->deliveryBody(['expected_total' => 34000, 'notes' => 'beda']), 'key-1')
            ->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_KEY_BENTROK');
        $this->assertSame(1, Order::query()->count());

        $this->postOrder($body)->assertStatus(400)->assertJsonPath('code', 'IDEMPOTENCY_KEY_WAJIB');
    }

    public function test_create_rejects_closed_store_changed_total_missing_stock_minimum_and_foreign_address(): void
    {
        $this->postOrder($this->deliveryBody(['expected_total' => 30000]), 'a')
            ->assertStatus(409)->assertJsonPath('code', 'TOTAL_BERUBAH')->assertJsonPath('details.total', 34000);

        $this->postOrder($this->deliveryBody(['items' => [['product_id' => $this->catFood->id, 'quantity' => 9]]]), 'b')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PRODUK_BERMASALAH')
            ->assertJsonPath('details.items.0.product_id', $this->catFood->id)
            ->assertJsonPath('details.items.0.reason', 'stok_kurang');

        $this->feed->update(['is_active' => false]);
        $this->postOrder($this->deliveryBody(), 'c')->assertUnprocessable()->assertJsonPath('details.items.0.reason', 'nonaktif');
        $this->feed->update(['is_active' => true]);

        $other = CustomerAccount::query()->create(['name' => 'Lain', 'email' => 'lain@example.com']);
        $foreign = $other->addresses()->create(['label' => 'X', 'recipient_name' => 'X', 'phone' => '6281111111111', 'address_line' => 'X', 'city' => 'X']);
        $this->postOrder($this->deliveryBody(['address_id' => $foreign->id]), 'd')
            ->assertUnprocessable()->assertJsonPath('code', 'ALAMAT_TIDAK_DITEMUKAN');

        $this->postOrder(['items' => [['product_id' => $this->feed->id, 'quantity' => 1]], 'delivery_method' => 'antar', 'payment_method' => 'transfer'], 'e')
            ->assertUnprocessable()->assertJsonValidationErrors(['address_id', 'delivery_area_id']);

        $this->postOrder($this->deliveryBody(['payment_method' => 'qris']), 'f')
            ->assertUnprocessable()->assertJsonPath('code', 'METODE_BAYAR_TIDAK_TERSEDIA');

        OrderSettings::save(['order_min_amount' => 50000]);
        $this->postOrder($this->deliveryBody(), 'g')->assertUnprocessable()->assertJsonPath('code', 'MINIMAL_BELANJA');

        OrderSettings::save(['orders_enabled' => false, 'order_min_amount' => null]);
        $this->postOrder($this->deliveryBody(), 'h')->assertStatus(503)->assertJsonPath('code', 'PESANAN_DITUTUP');

        $this->assertSame(0, Order::query()->count());
    }

    // --- Bayar, proses, kirim ----------------------------------------------------------------------

    public function test_transfer_flow_proof_verification_stock_customer_link_and_emails(): void
    {
        Notification::fake();
        $id = $this->postOrder($this->deliveryBody(), 'k')->assertCreated()->json('data.id');

        $this->post("/api/v1/customer/orders/{$id}/payment-proof", ['proof' => UploadedFile::fake()->image('bukti.jpg')], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'menunggu_verifikasi')
            ->assertJsonPath('data.can_cancel', false)
            ->assertJsonPath('data.can_upload_proof', true)
            ->assertJsonPath('data.timeline.1.note', 'Bukti bayar diunggah');

        $order = Order::query()->findOrFail($id);
        Storage::disk('local')->assertExists($order->payment_proof_path);
        $this->get("/api/v1/customer/orders/{$id}/payment-proof")->assertOk();

        // Bukti diganti: file lama dihapus.
        $oldPath = $order->payment_proof_path;
        $this->post("/api/v1/customer/orders/{$id}/payment-proof", ['proof' => UploadedFile::fake()->image('bukti2.png')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.timeline.2.note', 'Bukti bayar diganti');
        Storage::disk('local')->assertMissing($oldPath);

        // Pelanggan tidak bisa membatalkan setelah membayar.
        $this->postJson("/api/v1/customer/orders/{$id}/cancel")->assertStatus(409)->assertJsonPath('code', 'STATUS_TIDAK_SESUAI');

        $service = app(OrderService::class);
        $order = $service->verifyPayment($order->refresh(), $this->owner);

        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('8.000', $this->feed->refresh()->current_stock);
        $movement = InventoryMovement::query()->where('reference_type', 'order')->where('reference_id', $id)->firstOrFail();
        $this->assertSame(MovementType::Sale, $movement->movement_type);

        // Pesanan pertama yang diproses membuat Pelanggan toko dan menautkannya ke akun.
        $customer = Customer::query()->findOrFail($order->customer_id);
        $this->assertSame('Budi', $customer->name);
        $this->assertSame('081234567890', $customer->phone);
        $this->assertSame($customer->id, $this->account->refresh()->customer_id);

        $order = $service->ship($order, $this->owner, 'Diantar Pak Joko');
        $order = $service->complete($order, $this->owner);
        $this->assertSame(OrderStatus::Completed, $order->status);

        Notification::assertSentToTimes($this->account, OrderStatusChanged::class, 3);

        $this->getJson("/api/v1/customer/orders/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'selesai')
            ->assertJsonPath('data.delivery.shipping_note', 'Diantar Pak Joko')
            ->assertJsonPath('data.payment.instructions', null)
            ->assertJsonCount(6, 'data.timeline')
            ->assertJsonPath('data.timeline.3.by', 'toko');

        $this->getJson('/api/v1/customer/orders?status=selesai')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/customer/orders?status=berjalan')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_rejected_proof_returns_order_to_awaiting_payment_with_new_deadline(): void
    {
        $id = $this->postOrder($this->deliveryBody(), 'r')->json('data.id');
        $this->post("/api/v1/customer/orders/{$id}/payment-proof", ['proof' => UploadedFile::fake()->image('b.jpg')], ['Accept' => 'application/json'])->assertOk();

        $this->travel(5)->hours();
        app(OrderService::class)->rejectPayment(Order::query()->findOrFail($id), $this->owner, 'Nominal kurang');

        $this->getJson("/api/v1/customer/orders/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'menunggu_pembayaran')
            ->assertJsonPath('data.payment.rejection_reason', 'Nominal kurang')
            ->assertJsonPath('data.can_upload_proof', true);

        $this->assertEqualsWithDelta(now()->addHours(24)->getTimestamp(), Order::query()->findOrFail($id)->payment_due_at->getTimestamp(), 5);
        $this->assertSame('10.000', $this->feed->refresh()->current_stock);
    }

    public function test_pay_on_delivery_pickup_can_be_cancelled_by_customer_before_confirmation(): void
    {
        $this->account->forceFill(['phone' => '6289999999999', 'phone_verified_at' => now()])->save();

        $id = $this->postOrder([
            'items' => [['product_id' => $this->feed->id, 'quantity' => 1]],
            'delivery_method' => 'ambil',
            'payment_method' => 'bayar_di_tempat',
        ], 'p')->assertCreated()
            ->assertJsonPath('data.status', 'menunggu_konfirmasi')
            ->assertJsonPath('data.delivery_fee', 0)
            ->assertJsonPath('data.contact.phone', '6289999999999')
            ->assertJsonPath('data.payment.due_at', null)
            ->assertJsonPath('data.can_upload_proof', false)
            ->json('data.id');

        $this->post("/api/v1/customer/orders/{$id}/payment-proof", ['proof' => UploadedFile::fake()->image('b.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(409);

        $this->postJson("/api/v1/customer/orders/{$id}/cancel", ['reason' => 'Salah pesan'])
            ->assertOk()
            ->assertJsonPath('data.status', 'dibatalkan')
            ->assertJsonPath('data.cancel_reason', 'Salah pesan');

        $this->assertSame('10.000', $this->feed->refresh()->current_stock);
    }

    public function test_pickup_without_any_phone_is_rejected(): void
    {
        $this->postOrder([
            'items' => [['product_id' => $this->feed->id, 'quantity' => 1]],
            'delivery_method' => 'ambil',
            'payment_method' => 'bayar_di_tempat',
        ], 'n')->assertUnprocessable()->assertJsonPath('code', 'HP_DIPERLUKAN');
    }

    public function test_staff_cancel_after_processing_returns_stock_and_confirm_needs_enough_stock(): void
    {
        $service = app(OrderService::class);

        $first = Order::query()->findOrFail($this->postOrder($this->deliveryBody(['payment_method' => 'bayar_di_tempat', 'items' => [['product_id' => $this->catFood->id, 'quantity' => 4]]]), 'c1')->json('data.id'));
        $second = Order::query()->findOrFail($this->postOrder($this->deliveryBody(['payment_method' => 'bayar_di_tempat', 'items' => [['product_id' => $this->catFood->id, 'quantity' => 3]]]), 'c2')->json('data.id'));

        $service->confirm($first, $this->owner);
        $this->assertSame('1.000', $this->catFood->refresh()->current_stock);

        // Stok tinggal 1, pesanan kedua butuh 3: konfirmasi ditolak, status tidak berubah.
        try {
            $service->confirm($second, $this->owner);
            $this->fail('Seharusnya stok tidak cukup.');
        } catch (\App\Exceptions\InsufficientStockException) {
        }
        $this->assertSame(OrderStatus::AwaitingConfirmation, $second->refresh()->status);

        $service->cancelByStaff($first->refresh(), $this->owner, 'Pembeli tidak bisa dihubungi');
        $this->assertSame('5.000', $this->catFood->refresh()->current_stock);
        $this->assertSame(1, InventoryMovement::query()->where('reference_type', 'order')->where('movement_type', MovementType::SaleCancel)->count());

        $this->expectException(\App\Exceptions\OrderException::class);
        $service->cancelByStaff($first->refresh(), $this->owner, 'lagi');
    }

    public function test_overdue_unpaid_orders_are_cancelled_by_schedule(): void
    {
        $unpaid = $this->postOrder($this->deliveryBody(), 'o1')->json('data.id');
        $withProof = $this->postOrder($this->deliveryBody(), 'o2')->json('data.id');
        $this->post("/api/v1/customer/orders/{$withProof}/payment-proof", ['proof' => UploadedFile::fake()->image('b.jpg')], ['Accept' => 'application/json'])->assertOk();

        $this->travel(25)->hours();
        $this->artisan('orders:cancel-overdue')->expectsOutputToContain('1 pesanan')->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, Order::query()->findOrFail($unpaid)->status);
        $this->assertSame('Batas waktu pembayaran habis', Order::query()->findOrFail($unpaid)->cancel_reason);
        $this->assertSame(OrderStatus::AwaitingVerification, Order::query()->findOrFail($withProof)->status);
    }

    public function test_customer_link_uses_only_verified_phone_for_existing_store_customers(): void
    {
        $service = app(OrderService::class);
        // Pelanggan toko dengan nomor yang sama dengan nomor alamat (belum terverifikasi): tidak ditautkan.
        $existing = Customer::query()->create(['name' => 'Budi Kasir', 'phone' => '081234567890', 'is_active' => true]);

        $order = Order::query()->findOrFail($this->postOrder($this->deliveryBody(), 'l1')->json('data.id'));
        $order = $service->verifyPayment($order, $this->owner);

        $this->assertNull($order->customer_id);
        $this->assertNull($this->account->refresh()->customer_id);
        $this->assertSame(1, Customer::query()->count());

        // Nomor akun terverifikasi lewat OTP dan sama: ditautkan ke pelanggan yang sudah ada.
        $this->account->forceFill(['phone' => '6281234567890', 'phone_verified_at' => now()])->save();
        $order = Order::query()->findOrFail($this->postOrder($this->deliveryBody(), 'l2')->json('data.id'));
        $order = $service->verifyPayment($order, $this->owner);

        $this->assertSame($existing->id, $order->customer_id);
        $this->assertSame($existing->id, $this->account->refresh()->customer_id);
    }

    public function test_orders_of_other_accounts_are_not_found(): void
    {
        $id = $this->postOrder($this->deliveryBody(), 'x')->json('data.id');

        $other = CustomerAccount::query()->create(['name' => 'Lain', 'email' => 'lain@example.com']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($other);

        $this->getJson("/api/v1/customer/orders/{$id}")->assertNotFound()->assertJsonPath('code', 'TIDAK_DITEMUKAN');
        $this->postJson("/api/v1/customer/orders/{$id}/cancel")->assertNotFound();
        $this->getJson('/api/v1/customer/orders')->assertOk()->assertJsonPath('meta.total', 0);
    }

    // --- Dashboard ---------------------------------------------------------------------------------

    public function test_dashboard_lists_orders_verifies_payment_and_prints_invoice(): void
    {
        $id = $this->postOrder($this->deliveryBody(), 'd1')->json('data.id');
        $this->post("/api/v1/customer/orders/{$id}/payment-proof", ['proof' => UploadedFile::fake()->image('b.jpg')], ['Accept' => 'application/json'])->assertOk();
        $order = Order::query()->findOrFail($id);

        $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin, 'web');

        Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$order])->assertSee($order->order_no);

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Bukti masuk, perlu diperiksa')
            ->assertActionVisible('verifyPayment')
            ->assertActionHidden('confirm')
            ->callAction('internalNotes', ['internal_notes' => 'Cek mutasi BRI'])
            ->assertHasNoActionErrors();

        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->callAction('verifyPayment', ['note' => null])
            ->assertHasNoActionErrors()
            ->assertRedirect();

        $order->refresh();
        $this->assertSame(OrderStatus::Processing, $order->status);
        $this->assertSame($admin->id, $order->payment_verified_by);
        $this->assertSame('Cek mutasi BRI', $order->internal_notes);

        $this->get(route('filament.admin.orders.invoice', $order))->assertOk()->assertSee($order->order_no)->assertSee('Rp 34.000');
        $this->get(route('filament.admin.orders.proof', $order))->assertOk();

        // Catatan internal tidak pernah sampai ke pembeli.
        $this->getJson("/api/v1/customer/orders/{$id}")->assertOk()->assertDontSee('Cek mutasi BRI');
    }

    public function test_order_survives_account_deletion_and_still_opens_in_dashboard(): void
    {
        $order = Order::query()->findOrFail($this->postOrder($this->deliveryBody(), 'del')->json('data.id'));
        app(OrderService::class)->cancelByStaff($order, $this->owner, 'Tes');
        app(CustomerAccountService::class)->delete($this->account);

        $order->refresh();
        $this->assertSame($this->account->id, $order->customer_account_id);
        $this->assertSame('Budi', $order->customer_name);
        $this->assertSame('Jl. Mawar 1', $order->address_line);

        $this->actingAs($this->owner, 'web');
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])->assertOk()->assertSee($order->order_no)->assertSee('Jl. Mawar 1');
    }

    public function test_account_cannot_be_deleted_while_an_order_is_in_progress(): void
    {
        $service = app(OrderService::class);
        $order = Order::query()->findOrFail($this->postOrder($this->deliveryBody(), 'jalan')->json('data.id'));
        $this->account->forceFill(['phone' => '6281234567890', 'phone_verified_at' => now()])->save();

        $blocked = fn ($response) => $response->assertStatus(409)
            ->assertJsonPath('code', 'PESANAN_MASIH_BERJALAN')
            ->assertJsonPath('details.orders', [$order->order_no]);

        $blocked($this->deleteJson('/api/v1/customer/me', ['current_password' => 'rahasia123']));
        $blocked($this->postJson('/api/v1/customer/me/delete-otp'));

        $service->ship($service->verifyPayment($order, $this->owner), $this->owner);
        $blocked($this->deleteJson('/api/v1/customer/me', ['current_password' => 'rahasia123']));
        $this->assertSame('budi@example.com', $this->account->fresh()->email);
        $this->assertSame(1, $this->account->addresses()->count());

        $service->complete($order, $this->owner);
        $this->deleteJson('/api/v1/customer/me', ['current_password' => 'rahasia123'])->assertOk();
        $this->assertSoftDeleted($this->account);
    }

    public function test_account_deletion_scrubs_the_store_customer_created_from_its_orders(): void
    {
        [$customer] = $this->completedOrderCustomer('c1');
        $this->assertTrue($customer->from_online_store);
        $lastAuditId = (int) AuditLog::query()->max('id');

        app(CustomerAccountService::class)->delete($this->account->refresh());

        $customer = Customer::withTrashed()->findOrFail($customer->id);
        $this->assertTrue($customer->trashed());
        $this->assertSame(['Pelanggan dihapus', null, null, null, false],
            [$customer->name, $customer->phone, $customer->address, $customer->notes, $customer->is_active]);

        $logs = AuditLog::query()->where('id', '>', $lastAuditId)->get();
        $this->assertEqualsCanonicalizing(['customer', 'customer_account'], $logs->pluck('subject_type')->all());
        $this->assertDoesNotMatchRegularExpression('/budi|81234567890|Mawar/i', $logs->toJson());
    }

    public function test_account_deletion_keeps_store_customers_used_or_created_by_staff(): void
    {
        // Sudah punya nota kasir: dibiarkan utuh.
        [$customer, $order] = $this->completedOrderCustomer('c2');
        Transaction::query()->create([
            'invoice_no' => 'INV-TES', 'occurred_at' => now(), 'channel' => 'pos', 'source' => 'online', 'status' => 'paid',
            'user_id' => $this->owner->id, 'customer_id' => $customer->id, 'customer_name' => 'Budi', 'cashier_name' => 'Kasir',
            'total_amount' => 1000, 'payment_method' => 'tunai', 'paid_amount' => 1000, 'change_amount' => 0,
        ]);

        // Dibuat staf dan ditautkan manual: dibiarkan utuh.
        $manual = Customer::query()->create(['name' => 'Budi Langganan', 'phone' => '081999999999', 'is_active' => true]);
        $this->account->refresh()->forceFill(['customer_id' => $manual->id])->save();

        app(CustomerAccountService::class)->delete($this->account);

        $this->assertSame('Budi', $customer->fresh()->name);
        $this->assertSame('081234567890', $customer->fresh()->phone);
        $this->assertSame('Budi Langganan', $manual->fresh()->name);
        $this->assertSame($customer->id, $order->fresh()->customer_id);
    }

    public function test_store_settings_save_order_and_payment_settings(): void
    {
        $this->actingAs($this->owner, 'web');

        Livewire::test(StoreSettings::class)
            ->assertSet('data.orders_enabled', true)
            ->set('data.order_payment_hours', 12)
            ->set('data.order_min_amount', 25000)
            ->set('data.payment_note', 'Transfer sesuai total')
            ->set('data.order_pay_on_delivery_enabled', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(12, OrderSettings::paymentHours());
        $this->assertSame(25000, OrderSettings::minAmount());
        $this->assertSame([\App\Enums\OrderPaymentMethod::Transfer], OrderSettings::paymentMethods());
        $this->assertSame('1234567890', OrderSettings::bankAccounts()[0]['account_number']);
    }

    // --- Bantuan -----------------------------------------------------------------------------------

    private function deliveryBody(array $overrides = []): array
    {
        return array_merge([
            'items' => [['product_id' => $this->feed->id, 'quantity' => 2]],
            'delivery_method' => 'antar',
            'address_id' => $this->address->id,
            'delivery_area_id' => $this->area->id,
            'payment_method' => 'transfer',
        ], $overrides);
    }

    /** @return array{0: Customer, 1: Order} */
    private function completedOrderCustomer(string $key): array
    {
        $service = app(OrderService::class);
        $order = Order::query()->findOrFail($this->postOrder($this->deliveryBody(), $key)->json('data.id'));
        $order = $service->complete($service->ship($service->verifyPayment($order, $this->owner), $this->owner), $this->owner);

        return [Customer::query()->findOrFail($order->customer_id), $order];
    }

    private function postOrder(array $body, ?string $key = null)
    {
        return $this->postJson('/api/v1/customer/orders', $body, $key === null ? [] : ['Idempotency-Key' => $key]);
    }

    private function unitId(string $code): int
    {
        return Unit::query()->where('code', $code)->value('id');
    }
}
