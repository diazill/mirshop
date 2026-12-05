<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerCartItem;
use App\Services\CustomerAuth\CustomerCartService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Keranjang tersimpan di akun. `items[].product` berbentuk sama dengan daftar produk (`GET /products`).
 * Produk nonaktif atau terhapus dikeluarkan dan dilaporkan di `removed` (`reason`: `nonaktif`, `dihapus`,
 * `tidak_ditemukan`, `keranjang_penuh`). Harga dan stok selalu data terbaru; keranjang tidak menyimpan harga.
 */
#[Group('Akun pelanggan: keranjang', 'Keranjang tersimpan di akun toko online', weight: 9)]
class CustomerCartController extends Controller
{
    public function __construct(private readonly CustomerCartService $cart)
    {
    }

    /**
     * Isi keranjang.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cart->get($request->user())]);
    }

    /**
     * Ganti seluruh isi keranjang.
     *
     * Jumlah per produk 1–99, maksimal 100 produk berbeda. `items: []` mengosongkan keranjang.
     */
    public function replace(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cart->replace($request->user(), $this->items($request))]);
    }

    /**
     * Gabungkan keranjang tamu.
     *
     * Dipanggil saat login: isi keranjang browser digabung ke keranjang akun. Jumlah produk yang sama
     * dijumlahkan (maksimal 99).
     */
    public function merge(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cart->merge($request->user(), $this->items($request))]);
    }

    /** @return array<int, array{product_id: int, quantity: int}> */
    private function items(Request $request): array
    {
        $max = CustomerCartItem::MAX_ITEMS;

        $data = $request->validate([
            'items' => ['present', 'array', "max:{$max}"],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:' . CustomerCartItem::MAX_QUANTITY],
        ], [
            'items.max' => "Maksimal {$max} produk berbeda di keranjang.",
            'items.*.product_id.distinct' => 'Produk yang sama dikirim lebih dari sekali.',
            'items.*.quantity.max' => 'Jumlah per produk maksimal ' . CustomerCartItem::MAX_QUANTITY . '.',
        ]);

        return $data['items'];
    }
}
