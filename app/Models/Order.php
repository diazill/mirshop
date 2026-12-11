<?php

namespace App\Models;

use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Support\OrderSettings;
use App\Support\ProductImageUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Pesanan toko online. Dibuat dan diubah statusnya hanya lewat App\Services\OrderService; tidak pernah dihapus.
 * Riwayat status ada di order_status_histories.
 */
class Order extends Model
{
    public const DELIVERY = 'antar';

    public const PICKUP = 'ambil';

    public const DELIVERY_METHODS = [self::DELIVERY => 'Diantar', self::PICKUP => 'Ambil di toko'];

    protected $guarded = ['id'];

    protected $hidden = ['request_hash', 'idempotency_key', 'internal_notes', 'payment_proof_path'];

    protected $casts = [
        'status' => OrderStatus::class,
        'payment_method' => OrderPaymentMethod::class,
        'subtotal' => 'integer',
        'delivery_fee' => 'integer',
        'total' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
        'payment_due_at' => 'datetime',
        'payment_proof_uploaded_at' => 'datetime',
        'paid_at' => 'datetime',
        'stock_deducted_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    // --- Relasi ------------------------------------------------------------------------------------

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'customer_account_id')->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function deliveryArea(): BelongsTo
    {
        return $this->belongsTo(DeliveryArea::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_verified_by');
    }

    public function inventoryMovements(): MorphMany
    {
        return $this->morphMany(InventoryMovement::class, 'reference');
    }

    // --- Aturan ------------------------------------------------------------------------------------

    public function isDelivery(): bool
    {
        return $this->delivery_method === self::DELIVERY;
    }

    /** Pelanggan boleh membatalkan sendiri selama belum membayar / belum dikonfirmasi toko. */
    public function customerCanCancel(): bool
    {
        return in_array($this->status, [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation], true);
    }

    /** Bukti bayar boleh diunggah (atau diganti) sampai toko memverifikasinya. */
    public function canUploadProof(): bool
    {
        return $this->payment_method->needsProof()
            && in_array($this->status, [OrderStatus::AwaitingPayment, OrderStatus::AwaitingVerification], true);
    }

    public function hasPaymentProof(): bool
    {
        return $this->payment_proof_path !== null;
    }

    public function addressText(): ?string
    {
        if (! $this->isDelivery()) {
            return null;
        }

        return collect([$this->address_line, $this->district, $this->city, $this->province, $this->postal_code])
            ->filter()
            ->implode(', ');
    }

    // --- API toko online -----------------------------------------------------------------------------

    /** Ringkasan untuk daftar pesanan. */
    public function toApiSummary(): array
    {
        $first = $this->items->first();

        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'total' => $this->total,
            'item_count' => $this->items->count(),
            'first_item' => $first ? ['title' => $first->title, 'image' => $this->itemImage($first)] : null,
            'payment_method' => $this->payment_method->value,
            'payment_due_at' => $this->status === OrderStatus::AwaitingPayment ? $this->payment_due_at?->toIso8601String() : null,
            'delivery_method' => $this->delivery_method,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /** Detail untuk halaman pesanan. Catatan internal dan nama staf tidak pernah dikirim. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->items->map(fn (OrderItem $item): array => [
                'product_id' => $item->product_id,
                'slug' => $item->product?->slug,
                'title' => $item->title,
                'unit' => $item->unit_name,
                'image' => $this->itemImage($item),
                'quantity' => (float) $item->qty == (int) $item->qty ? (int) $item->qty : (float) $item->qty,
                'price' => $item->price,
                'subtotal' => $item->subtotal,
            ])->values()->all(),
            'subtotal' => $this->subtotal,
            'delivery_fee' => $this->delivery_fee,
            'total' => $this->total,
            'contact' => ['name' => $this->customer_name, 'phone' => $this->customer_phone],
            'delivery' => [
                'method' => $this->delivery_method,
                'method_label' => self::DELIVERY_METHODS[$this->delivery_method] ?? $this->delivery_method,
                'area' => $this->delivery_area_name,
                'address' => $this->isDelivery() ? [
                    'recipient_name' => $this->recipient_name,
                    'phone' => $this->recipient_phone,
                    'address_line' => $this->address_line,
                    'district' => $this->district,
                    'city' => $this->city,
                    'province' => $this->province,
                    'postal_code' => $this->postal_code,
                    'notes' => $this->address_notes,
                ] : null,
                'shipping_note' => $this->shipping_note,
            ],
            'payment' => [
                'method' => $this->payment_method->value,
                'method_label' => $this->payment_method->label(),
                'due_at' => $this->status === OrderStatus::AwaitingPayment ? $this->payment_due_at?->toIso8601String() : null,
                'proof_uploaded_at' => $this->payment_proof_uploaded_at?->toIso8601String(),
                'rejection_reason' => $this->status === OrderStatus::AwaitingPayment ? $this->payment_rejection_reason : null,
                'paid_at' => $this->paid_at?->toIso8601String(),
                // Tujuan pembayaran ditampilkan selama pesanan belum dibayar.
                'instructions' => $this->canUploadProof() ? OrderSettings::paymentInstructions($this->payment_method) : null,
            ],
            'notes' => $this->customer_notes,
            'cancel_reason' => $this->cancel_reason,
            'can_cancel' => $this->customerCanCancel(),
            'can_upload_proof' => $this->canUploadProof(),
            'timeline' => $this->histories->map(fn (OrderStatusHistory $h): array => [
                'status' => $h->to_status,
                'status_label' => OrderStatus::tryFrom($h->to_status)?->label() ?? $h->to_status,
                'by' => $h->actor === OrderStatusHistory::ACTOR_CUSTOMER ? 'pelanggan' : 'toko',
                'note' => $h->note,
                'at' => $h->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function itemImage(OrderItem $item): ?string
    {
        $images = $item->product?->images;

        if (! $images || $images->isEmpty()) {
            return null;
        }

        $primary = $images->firstWhere('is_primary', true) ?? $images->sortBy('sort_order')->first();

        return ProductImageUrl::for($primary->image_url);
    }
}
