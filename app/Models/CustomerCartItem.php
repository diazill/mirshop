<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Isi keranjang akun toko online. Tidak menyimpan harga: harga dan stok selalu dibaca dari produk. */
class CustomerCartItem extends Model
{
    public const MAX_QUANTITY = 99;

    public const MAX_ITEMS = 100;

    protected $fillable = ['product_id', 'product_unit_id', 'quantity'];

    protected $casts = ['quantity' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
