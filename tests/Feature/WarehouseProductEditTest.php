<?php

namespace Tests\Feature;

use App\Enums\MovementType;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Mode Gudang: edit nama, harga, berat, dan harga per satuan dari HP. */
class WarehouseProductEditTest extends TestCase
{
    use RefreshDatabase;

    private Product $feed;
    private ProductUnit $kg;
    private ProductUnit $sack;

    protected function setUp(): void
    {
        parent::setUp();

        $this->feed = Product::query()->create([
            'title' => 'Pakan Ayam', 'price' => 9000, 'cost_price' => 8000, 'weight_gram' => 1000, 'is_active' => false,
        ]);
        $this->kg = $this->feed->units()->create(['unit_id' => $this->unitId('KG'), 'is_base' => true, 'allow_decimal_qty' => true]);
        $this->sack = $this->feed->units()->create(['unit_id' => $this->unitId('KRG'), 'conversion_qty' => 50, 'barcode' => '899050']);
        $this->sack->prices()->create(['price_type' => 'eceran', 'min_qty' => 1, 'price' => 420000]);
    }

    public function test_warehouse_opens_the_edit_form_of_an_inactive_product_without_cost(): void
    {
        $this->loginAs('gudang');

        $this->getJson("/api/v1/products/{$this->feed->id}/edit")
            ->assertOk()
            ->assertJsonPath('data.title', 'Pakan Ayam')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.units.0.unit_name', 'Kg')
            ->assertJsonPath('data.units.1.price_tiers.0.price', 420000)
            ->assertJsonMissingPath('data.cost_price')
            ->assertJsonMissingPath('data.units.0.cost_price');

        $this->loginAs('kasir');
        $this->getJson("/api/v1/products/{$this->feed->id}/edit")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/products/{$this->feed->id}/edit")->assertUnauthorized();
    }

    public function test_warehouse_changes_price_weight_and_name_and_it_is_audited(): void
    {
        $staff = $this->loginAs('gudang');
        $cat = Category::query()->create(['name' => 'Unggas']);

        $this->patchJson("/api/v1/products/{$this->feed->id}", [
            'title' => 'Pakan Ayam Super',
            'price' => 9500,
            'weight_gram' => 1000,
            'category_id' => $cat->id,
            'expected' => ['price' => 9000, 'title' => 'Pakan Ayam'],
        ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Pakan Ayam Super')
            ->assertJsonPath('data.price', 9500)
            ->assertJsonPath('data.category.name', 'Unggas');

        $this->assertSame(8000, $this->feed->refresh()->cost_price); // HPP tidak tersentuh
        $this->assertSame('pakan-ayam', $this->feed->slug); // alamat toko online tetap

        $log = AuditLog::query()->where('subject_type', 'product')->where('action', 'updated')->sole();
        $this->assertSame([$staff->id, 'api'], [$log->user_id, $log->channel]);
        $this->assertSame([9000, 9500], $log->changes['price']);
    }

    public function test_conflicting_edit_is_rejected_but_a_sale_in_between_is_not_a_conflict(): void
    {
        $this->loginAs('gudang');

        // Stok berubah (penjualan/pembelian) sejak form dibuka: bukan bentrok.
        app(StockService::class)->increase($this->feed, 1, MovementType::Purchase, $this->sack);
        $this->patchJson("/api/v1/products/{$this->feed->id}", ['weight_gram' => 1100, 'expected' => ['weight_gram' => 1000]])->assertOk();

        // Owner mengubah harga lebih dulu: gudang yang masih melihat harga lama ditolak.
        $this->feed->update(['price' => 9900]);
        $this->patchJson("/api/v1/products/{$this->feed->id}", ['price' => 9500, 'expected' => ['price' => 9000]])
            ->assertStatus(409)
            ->assertJsonPath('code', 'DATA_SUDAH_BERUBAH')
            ->assertJsonPath('details.price', 9900);

        $this->assertSame(9900, $this->feed->refresh()->price);
    }

    public function test_only_owner_or_admin_can_activate_and_invalid_input_is_rejected(): void
    {
        $this->loginAs('gudang');
        $this->patchJson("/api/v1/products/{$this->feed->id}", ['is_active' => true])->assertForbidden()->assertJsonPath('code', 'AKSES_DITOLAK');
        $this->patchJson("/api/v1/products/{$this->feed->id}", [])->assertUnprocessable()->assertJsonPath('code', 'VALIDASI_GAGAL');
        $this->patchJson("/api/v1/products/{$this->feed->id}", ['weight_gram' => 0, 'price' => -1])->assertJsonValidationErrors(['weight_gram', 'price']);
        $this->patchJson("/api/v1/products/{$this->feed->id}", ['cost_price' => 1])->assertUnprocessable(); // HPP tidak bisa diubah dari HP
        $this->assertFalse($this->feed->refresh()->is_active);

        $this->loginAs('admin');
        $this->patchJson("/api/v1/products/{$this->feed->id}", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_warehouse_replaces_unit_prices_and_scan_shows_the_new_price(): void
    {
        $this->loginAs('gudang');

        $this->putJson("/api/v1/product-units/{$this->sack->id}/prices", ['prices' => [
            ['price_type' => 'eceran', 'min_qty' => 1, 'price' => 430000],
            ['price_type' => 'grosir', 'min_qty' => 5, 'price' => 415000],
        ]])
            ->assertOk()
            ->assertJsonPath('data.price', 430000)
            ->assertJsonCount(2, 'data.price_tiers');

        // Harga eceran diubah di tempat (audit: lama → baru), bukan dihapus lalu dibuat ulang.
        $log = AuditLog::query()->where('subject_type', 'product_price')->where('action', 'updated')->sole();
        $this->assertSame([420000, 430000], $log->changes['price']);

        $this->getJson('/api/v1/barcode/899050')->assertJsonPath('data.price', 430000);

        // Daftar kosong = kembali ke harga dasar × isi.
        $this->putJson("/api/v1/product-units/{$this->sack->id}/prices", ['prices' => []])
            ->assertOk()
            ->assertJsonPath('data.price', 450000);

        $this->putJson("/api/v1/product-units/{$this->sack->id}/prices", ['prices' => [
            ['price_type' => 'eceran', 'min_qty' => 1, 'price' => 1],
            ['price_type' => 'eceran', 'min_qty' => 1.0, 'price' => 2],
        ]])->assertUnprocessable()->assertJsonPath('code', 'VALIDASI_GAGAL');
        $this->putJson("/api/v1/product-units/{$this->sack->id}/prices", ['prices' => [['price_type' => 'langganan', 'min_qty' => 1, 'price' => 1]]])
            ->assertJsonValidationErrors('prices.0.price_type');

        $this->feed->delete();
        $this->putJson("/api/v1/product-units/{$this->sack->id}/prices", ['prices' => []])->assertJsonPath('code', 'PRODUK_DIHAPUS');
        $this->getJson("/api/v1/products/{$this->feed->id}/edit")->assertNotFound();
    }

    private function loginAs(string $role): User
    {
        static $n = 0;
        $n++;
        $user = User::query()->create([
            'name' => ucfirst($role) . " {$n}", 'email' => "{$role}{$n}@example.test",
            'password' => 'password', 'role' => $role, 'is_active' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function unitId(string $code): int
    {
        return Unit::query()->where('code', $code)->value('id');
    }
}
