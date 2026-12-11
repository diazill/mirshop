<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Item pesanan online dalam satuan dasar produk. Nama, satuan, dan harga disalin saat checkout. */
class OrderItem extends Model
{
    protected $fillable = ['product_id', 'product_unit_id', 'title', 'unit_name', 'qty', 'price', 'cost_price_at_time', 'subtotal'];

    protected $hidden = ['cost_price_at_time'];

    protected $casts = [
        'qty' => 'decimal:3',
        'price' => 'integer',
        'cost_price_at_time' => 'integer',
        'subtotal' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }
}
