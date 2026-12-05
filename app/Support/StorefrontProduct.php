<?php

namespace App\Support;

use App\Models\Product;

/**
 * Bentuk produk untuk toko online (daftar/detail produk, isi keranjang akun). HPP dan jumlah stok tidak
 * pernah dikirim, hanya stock_status.
 */
final class StorefrontProduct
{
    /** Relasi yang perlu dimuat sebelum payload(). */
    public static function relations(): array
    {
        return [
            'category:id,name,slug',
            'brand:id,name,slug,logo',
            'images' => fn ($query) => $query
                ->select(['id', 'product_id', 'image_url', 'is_primary', 'sort_order'])
                ->orderByDesc('is_primary')
                ->orderBy('sort_order'),
        ];
    }

    public static function payload(Product $product): array
    {
        $images = $product->images
            ->map(fn ($image): array => [
                'id' => $image->id,
                'url' => ProductImageUrl::for($image->image_url),
                'is_primary' => $image->is_primary,
                'sort_order' => $image->sort_order,
            ])
            ->values();

        $primaryImage = $images->firstWhere('is_primary', true) ?? $images->first();

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'title' => $product->title,
            'blurb' => $product->blurb,
            'price' => $product->price,
            'weight_gram' => $product->weight_gram,
            'stock_status' => $product->current_stock > 0 ? 'tersedia' : 'habis',
            'is_best_product' => $product->is_best_product,
            'category' => $product->category
                ? ['id' => $product->category->id, 'name' => $product->category->name, 'slug' => $product->category->slug]
                : null,
            'brand' => $product->brand
                ? [
                    'id' => $product->brand->id,
                    'name' => $product->brand->name,
                    'slug' => $product->brand->slug,
                    'logo_url' => ProductImageUrl::for($product->brand->logo),
                ]
                : null,
            'image' => $primaryImage['url'] ?? null,
            'images' => $images,
            'updated_at' => $product->updated_at?->toIso8601String(),
        ];
    }
}
