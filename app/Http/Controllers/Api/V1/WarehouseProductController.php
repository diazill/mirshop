<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DataChangedException;
use App\Exceptions\ProductDeletedException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductPrice;
use App\Models\ProductUnit;
use App\Services\PricingService;
use App\Support\ProductImageUrl;
use App\Support\ProductUnitPayload;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Edit data barang dari aplikasi HP (Mode Gudang, online). HPP tidak pernah dikirim atau diubah di sini.
 * Setiap perubahan tercatat di audit log dengan nama staf yang mengubah.
 */
#[Group('Gudang', 'Kelola barang dari aplikasi HP: barcode, stok, foto. Online.', weight: 5)]
class WarehouseProductController extends Controller
{
    /** Field yang boleh diubah lewat PATCH. is_active hanya owner/admin. */
    private const EDITABLE = ['title', 'blurb', 'price', 'weight_gram', 'min_stock', 'category_id', 'brand_id', 'is_best_product', 'is_active'];

    /**
     * Data barang untuk form edit.
     *
     * Termasuk barang nonaktif. Berisi semua satuan beserta harga per satuan (eceran/grosir) dan foto.
     * HPP tidak dikirim. Barang yang sudah dihapus → 404.
     * Peran: owner, admin, gudang.
     */
    public function show(Product $product, PricingService $pricing): JsonResponse
    {
        return response()->json(['data' => $this->payload($product, $pricing)]);
    }

    /**
     * Ubah data barang.
     *
     * Kirim hanya field yang diubah. `price` = harga eceran per 1 satuan dasar, dipakai untuk satuan yang
     * tidak punya harga khusus (harga khusus diubah lewat PUT /product-units/{id}/prices).
     * `expected` (disarankan): nilai lama field yang diubah, seperti terlihat di HP. Bila orang lain sudah
     * mengubah field itu lebih dulu → 409 `DATA_SUDAH_BERUBAH`, `details` = nilai sekarang.
     * `is_active` hanya boleh owner/admin (gudang → 403 `AKSES_DITOLAK`).
     * Peran: owner, admin, gudang.
     */
    public function update(Request $request, Product $product, PricingService $pricing): JsonResponse
    {
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'min:2', 'max:255'],
            'blurb' => ['sometimes', 'nullable', 'string', 'max:5000'],
            /** Harga eceran per 1 satuan dasar, rupiah. */
            'price' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            /** Berat 1 satuan dasar dalam gram (untuk ongkir toko online). */
            'weight_gram' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            /** Batas stok menipis, dalam satuan dasar. null = tanpa peringatan. */
            'min_stock' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'brand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('brands', 'id')],
            'is_best_product' => ['sometimes', 'boolean'],
            /** Tampil di toko online dan bisa dijual. Hanya owner/admin. */
            'is_active' => ['sometimes', 'boolean'],
            /** Nilai lama field yang diubah, mis. {"price": 9000}. */
            'expected' => ['sometimes', 'array'],
        ], [
            'title.min' => 'Nama barang minimal 2 karakter.',
            'weight_gram.min' => 'Berat minimal 1 gram.',
            'price.max' => 'Harga di luar batas wajar.',
        ]);

        $changes = array_intersect_key($data, array_flip(self::EDITABLE));

        if ($changes === []) {
            return response()->json([
                'code' => 'VALIDASI_GAGAL',
                'message' => 'Tidak ada data yang diubah.',
                'errors' => ['data' => ['Kirim minimal satu field yang diubah.']],
            ], 422);
        }

        abort_if(
            array_key_exists('is_active', $changes) && ! $request->user()->hasRole('owner', 'admin'),
            403,
            'Hanya owner atau admin yang bisa mengaktifkan/menonaktifkan barang.',
        );

        DB::transaction(function () use ($product, $changes, $data): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->assertUnchanged($locked, array_intersect_key($data['expected'] ?? [], $changes));

            $locked->fill($changes)->save();
        });

        return response()->json(['data' => $this->payload($product->refresh(), $pricing)]);
    }

    /**
     * Atur harga per satuan.
     *
     * Mengganti seluruh daftar harga satuan ini. `price_type`: `eceran` atau `grosir`; `min_qty` = mulai
     * jumlah berapa harga berlaku (dalam satuan ini). Daftar kosong = satuan memakai harga dasar × isi.
     * Hasil sama dengan scan barcode.
     * Peran: owner, admin, gudang.
     */
    public function prices(Request $request, ProductUnit $productUnit, PricingService $pricing): JsonResponse
    {
        $data = $request->validate([
            'prices' => ['present', 'array', 'max:20'],
            'prices.*.price_type' => ['required', Rule::in(['eceran', 'grosir'])],
            'prices.*.min_qty' => ['required', 'numeric', 'gt:0', 'max:99999'],
            'prices.*.price' => ['required', 'integer', 'min:0', 'max:100000000'],
        ], [
            'prices.present' => 'Field prices wajib dikirim (boleh daftar kosong).',
        ]);

        $rows = collect($data['prices'])->map(fn (array $row): array => [
            'price_type' => $row['price_type'],
            'min_qty' => number_format((float) $row['min_qty'], 3, '.', ''),
            'price' => (int) $row['price'],
        ]);

        if ($rows->duplicates(fn (array $row): string => "{$row['price_type']}|{$row['min_qty']}")->isNotEmpty()) {
            return response()->json([
                'code' => 'VALIDASI_GAGAL',
                'message' => 'Ada harga ganda untuk jenis dan jumlah minimal yang sama.',
                'errors' => ['prices' => ['Jenis harga + mulai jumlah tidak boleh sama.']],
            ], 422);
        }

        $product = $productUnit->product()->withTrashed()->first();
        if ($product?->trashed()) {
            throw new ProductDeletedException($product->title);
        }

        DB::transaction(function () use ($productUnit, $rows): void {
            $existing = $productUnit->prices()->lockForUpdate()->get()
                ->keyBy(fn (ProductPrice $p): string => $p->price_type . '|' . number_format((float) $p->min_qty, 3, '.', ''));
            $keep = [];

            // Ubah di tempat bila jenis + jumlah sama, agar audit log menunjukkan harga lama → baru.
            foreach ($rows as $row) {
                $key = "{$row['price_type']}|{$row['min_qty']}";
                $keep[] = $key;

                if ($price = $existing->get($key)) {
                    $price->update(['price' => $row['price']]);
                } else {
                    $productUnit->prices()->create($row);
                }
            }

            // Bukan except(): kuncinya berisi titik ("eceran|1.000") yang dibaca except() sebagai jalur bersarang.
            $existing
                ->reject(fn (ProductPrice $p, string $key): bool => in_array($key, $keep, true))
                ->each(fn (ProductPrice $p) => $p->delete());
        });

        return response()->json(['data' => ProductUnitPayload::make($productUnit->refresh()->load('prices'), $pricing)]);
    }

    /** @param  array<string, mixed>  $expected */
    private function assertUnchanged(Product $product, array $expected): void
    {
        $conflicts = [];

        foreach ($expected as $field => $old) {
            $current = $product->getAttribute($field);
            $same = match (true) {
                $current === null || $old === null => $current === $old,
                is_bool($current) => $current === filter_var($old, FILTER_VALIDATE_BOOLEAN),
                is_numeric($current) && is_numeric($old) => (float) $current === (float) $old,
                default => (string) $current === (string) $old,
            };

            if (! $same) {
                $conflicts[$field] = $current;
            }
        }

        if ($conflicts !== []) {
            throw new DataChangedException($conflicts);
        }
    }

    private function payload(Product $product, PricingService $pricing): array
    {
        $product->load([
            'category:id,name',
            'brand:id,name',
            'units' => fn ($q) => $q->orderByDesc('is_base')->orderBy('conversion_qty'),
            'units.unit',
            'units.prices',
            'images' => fn ($q) => $q->orderByDesc('is_primary')->orderBy('sort_order'),
        ]);

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'title' => $product->title,
            'blurb' => $product->blurb,
            'price' => $product->price,
            'weight_gram' => $product->weight_gram,
            'min_stock' => $product->min_stock,
            'current_stock' => $product->current_stock,
            'is_active' => $product->is_active,
            'is_best_product' => $product->is_best_product,
            'category' => $product->category ? ['id' => $product->category->id, 'name' => $product->category->name] : null,
            'brand' => $product->brand ? ['id' => $product->brand->id, 'name' => $product->brand->name] : null,
            'units' => $product->units->map(fn (ProductUnit $unit): array => ProductUnitPayload::make($unit->setRelation('product', $product), $pricing))->values(),
            'images' => $product->images->map(fn (ProductImage $image): array => [
                'id' => $image->id,
                'url' => ProductImageUrl::for($image->image_url),
                'is_primary' => $image->is_primary,
            ])->values(),
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }
}
