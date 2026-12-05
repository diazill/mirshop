<?php

namespace App\Services\CustomerAuth;

use App\Models\CustomerAccount;
use App\Models\CustomerCartItem;
use App\Models\Product;
use App\Support\StorefrontProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keranjang tersimpan di akun toko online. Tidak menyimpan harga: setiap jawaban memakai data produk terbaru.
 * Produk nonaktif, terhapus, atau tidak ada dikeluarkan dan dilaporkan di `removed`.
 */
class CustomerCartService
{
    /** @return array{items: array, removed: array} */
    public function get(CustomerAccount $account): array
    {
        return $this->respond($account, $this->purgeUnavailable($account));
    }

    /**
     * Ganti seluruh isi keranjang.
     *
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     */
    public function replace(CustomerAccount $account, array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $quantities[(int) $item['product_id']] = (int) $item['quantity'];
        }

        return $this->store($account, $quantities);
    }

    /**
     * Gabungkan keranjang tamu (browser) saat login. Jumlah produk yang sama dijumlahkan, maksimal 99.
     *
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     */
    public function merge(CustomerAccount $account, array $items): array
    {
        $quantities = $account->cartItems()->pluck('quantity', 'product_id')->map(fn ($q) => (int) $q)->all();

        foreach ($items as $item) {
            $id = (int) $item['product_id'];
            $quantities[$id] = min(CustomerCartItem::MAX_QUANTITY, ($quantities[$id] ?? 0) + (int) $item['quantity']);
        }

        return $this->store($account, $quantities);
    }

    /** @param  array<int, int>  $quantities  product_id => jumlah */
    private function store(CustomerAccount $account, array $quantities): array
    {
        $products = Product::withTrashed()->whereIn('id', array_keys($quantities))->get(['id', 'is_active', 'deleted_at'])->keyBy('id');
        $removed = [];
        $keep = [];

        foreach ($quantities as $productId => $quantity) {
            $reason = $this->unavailableReason($products->get($productId));

            if ($reason !== null) {
                $removed[] = ['product_id' => $productId, 'reason' => $reason];
            } elseif (count($keep) >= CustomerCartItem::MAX_ITEMS) {
                $removed[] = ['product_id' => $productId, 'reason' => 'keranjang_penuh'];
            } else {
                $keep[$productId] = $quantity;
            }
        }

        DB::transaction(function () use ($account, $keep): void {
            $account->cartItems()->whereNotIn('product_id', array_keys($keep))->delete();

            foreach ($keep as $productId => $quantity) {
                $account->cartItems()->updateOrCreate(['product_id' => $productId], ['quantity' => $quantity]);
            }
        });

        return $this->respond($account, $removed);
    }

    /** Keluarkan produk yang sudah tidak dijual. @return array<int, array{product_id: int, reason: string}> */
    private function purgeUnavailable(CustomerAccount $account): array
    {
        $items = $account->cartItems()->with('product:id,is_active,deleted_at')->get();
        $removed = [];

        foreach ($items as $item) {
            if (($reason = $this->unavailableReason($item->product)) !== null) {
                $removed[] = ['product_id' => $item->product_id, 'reason' => $reason];
                $item->delete();
            }
        }

        return $removed;
    }

    private function unavailableReason(?Product $product): ?string
    {
        return match (true) {
            $product === null => 'tidak_ditemukan',
            $product->trashed() => 'dihapus',
            ! $product->is_active => 'nonaktif',
            default => null,
        };
    }

    private function respond(CustomerAccount $account, array $removed): array
    {
        /** @var Collection<int, CustomerCartItem> $items */
        $items = $account->cartItems()->orderBy('id')->get();
        $products = Product::query()
            ->whereIn('id', $items->pluck('product_id'))
            ->where('is_active', true)
            ->with(StorefrontProduct::relations())
            ->get()
            ->keyBy('id');

        return [
            'items' => $items
                ->filter(fn (CustomerCartItem $item) => $products->has($item->product_id))
                ->map(fn (CustomerCartItem $item): array => [
                    'product' => StorefrontProduct::payload($products->get($item->product_id)),
                    'quantity' => $item->quantity,
                ])
                ->values()
                ->all(),
            'removed' => $removed,
        ];
    }
}
