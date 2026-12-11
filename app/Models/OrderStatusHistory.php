<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Satu perubahan status pesanan. Tidak bisa diubah atau dihapus. */
class OrderStatusHistory extends Model
{
    public const ACTOR_CUSTOMER = 'pelanggan';

    public const ACTOR_STAFF = 'staf';

    public const ACTOR_SYSTEM = 'sistem';

    public const UPDATED_AT = null;

    protected $fillable = ['from_status', 'to_status', 'actor', 'user_id', 'actor_name', 'note'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Riwayat status pesanan tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Riwayat status pesanan tidak boleh dihapus.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function toLabel(): string
    {
        return OrderStatus::tryFrom($this->to_status)?->label() ?? $this->to_status;
    }
}
