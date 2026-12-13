<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Exceptions\CustomerAccountException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\OrderException;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerAddress;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\User;
use App\Notifications\OrderStatusChanged;
use App\Support\OrderSettings;
use App\Support\PhoneNumber;
use App\Support\StorefrontProduct;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pesanan toko online, dari checkout sampai selesai/batal.
 *
 * - Harga = harga produk di toko online (`products.price`, per satuan dasar) saat checkout, lalu disalin.
 * - Stok dicek saat checkout tetapi baru dikurangi saat pesanan diproses (pembayaran diverifikasi /
 *   bayar di tempat dikonfirmasi). Pesanan yang sudah diproses lalu dibatalkan mengembalikan stoknya.
 * - Pesanan pertama yang diproses menautkan akun ke Pelanggan toko (atau membuatnya), sesuai keputusan owner.
 * - Setiap perubahan status tercatat di order_status_histories.
 */
class OrderService
{
    public function __construct(private readonly StockService $stock)
    {
    }

    // --- Checkout ----------------------------------------------------------------------------------

    /**
     * Hitung keranjang tanpa membuat pesanan (halaman checkout). Masalah dilaporkan di `problems`, tidak dilempar.
     *
     * @param  array<string, mixed>  $input
     */
    public function quote(CustomerAccount $account, array $input): array
    {
        $lines = $this->priceLines($input['items']);
        $subtotal = $this->subtotal($lines);
        $problems = $this->lineProblems($lines);
        $fee = null;

        if (($input['delivery_method'] ?? null) === Order::PICKUP) {
            $fee = 0;
        } elseif (($input['delivery_method'] ?? null) === Order::DELIVERY && isset($input['delivery_area_id'])) {
            $area = DeliveryArea::query()->where('is_active', true)->find($input['delivery_area_id']);
            if ($area) {
                $fee = $area->fee;
            } else {
                $problems[] = ['code' => 'AREA_TIDAK_TERSEDIA', 'message' => 'Area antar tidak tersedia. Pilih area lain.'];
            }
        }

        if (($min = OrderSettings::minAmount()) !== null && $subtotal < $min) {
            $problems[] = ['code' => 'MINIMAL_BELANJA', 'message' => $this->minimumMessage($min)];
        }

        if (! OrderSettings::checkoutOptions()['enabled']) {
            $problems[] = ['code' => 'PESANAN_DITUTUP', 'message' => OrderException::closed()->getMessage()];
        }

        return [
            'items' => $lines->map(fn (array $line): array => [
                'product_id' => $line['product_id'],
                'product' => $line['reason'] === null || in_array($line['reason'], ['stok_habis', 'stok_kurang'], true)
                    ? StorefrontProduct::payload($line['product'])
                    : null,
                'quantity' => $line['quantity'],
                'price' => $line['price'],
                'subtotal' => $line['subtotal'],
                'available' => $line['reason'] === null,
                'reason' => $line['reason'],
            ])->all(),
            'subtotal' => $subtotal,
            'delivery_fee' => $fee,
            'total' => $subtotal + ($fee ?? 0),
            'min_order_amount' => OrderSettings::minAmount(),
            'problems' => $problems,
        ];
    }

    /**
     * Buat pesanan. Kirim ulang dengan Idempotency-Key yang sama mengembalikan pesanan yang sama
     * (wasRecentlyCreated = false); kunci sama dengan isi berbeda → 409.
     *
     * @param  array<string, mixed>  $input
     */
    public function create(CustomerAccount $account, array $input, string $idempotencyKey): Order
    {
        $hash = hash('sha256', json_encode($input));

        if ($existing = $this->findReplay($account, $idempotencyKey, $hash)) {
            return $existing;
        }

        if (! OrderSettings::enabled()) {
            throw OrderException::closed();
        }

        $deliveryMethod = (string) $input['delivery_method'];
        $paymentMethod = OrderPaymentMethod::from((string) $input['payment_method']);

        if (! in_array($deliveryMethod, OrderSettings::deliveryMethods(), true)) {
            throw new OrderException('PENGIRIMAN_TIDAK_TERSEDIA', 'Cara terima barang ini sedang tidak tersedia. Pilih cara lain.');
        }

        if (! in_array($paymentMethod, OrderSettings::paymentMethods(), true)) {
            throw new OrderException('METODE_BAYAR_TIDAK_TERSEDIA', 'Cara bayar ini sedang tidak tersedia. Pilih cara lain.');
        }

        [$address, $area] = $deliveryMethod === Order::DELIVERY ? $this->deliveryTarget($account, $input) : [null, null];
        $phone = $address?->phone ?? ($input['contact_phone'] ?? null) ?? $account->phone;
        $phone = PhoneNumber::normalize($phone);

        if ($phone === null) {
            throw new OrderException('HP_DIPERLUKAN', 'Isi nomor HP yang bisa dihubungi untuk pesanan ini.');
        }

        $lines = $this->priceLines($input['items']);

        if (($problems = $this->lineProblems($lines)) !== []) {
            throw new OrderException('PRODUK_BERMASALAH', $problems[0]['message'], 422, [
                'items' => $lines->filter(fn (array $l): bool => $l['reason'] !== null)
                    ->map(fn (array $l): array => ['product_id' => $l['product_id'], 'reason' => $l['reason']])
                    ->values()->all(),
            ]);
        }

        $subtotal = $this->subtotal($lines);
        $fee = $area?->fee ?? 0;
        $total = $subtotal + $fee;

        if (($min = OrderSettings::minAmount()) !== null && $subtotal < $min) {
            throw new OrderException('MINIMAL_BELANJA', $this->minimumMessage($min), 422, ['min_order_amount' => $min]);
        }

        if (isset($input['expected_total']) && (int) $input['expected_total'] !== $total) {
            throw new OrderException('TOTAL_BERUBAH', 'Harga atau ongkir berubah. Periksa kembali total pesanan Anda.', 409, [
                'total' => $total,
                'subtotal' => $subtotal,
                'delivery_fee' => $fee,
            ]);
        }

        try {
            $order = DB::transaction(function () use ($account, $input, $idempotencyKey, $hash, $deliveryMethod, $paymentMethod, $address, $area, $phone, $lines, $subtotal, $fee, $total): Order {
                // Kunci akun: penghapusan akun yang bersamaan menunggu, lalu melihat pesanan ini (atau sebaliknya).
                if (! CustomerAccount::query()->whereKey($account->id)->lockForUpdate()->first()) {
                    throw CustomerAccountException::inactive();
                }

                $status = $paymentMethod->needsProof() ? OrderStatus::AwaitingPayment : OrderStatus::AwaitingConfirmation;

                $order = Order::query()->create([
                    'status' => $status,
                    'customer_account_id' => $account->id,
                    'customer_id' => $account->customer_id,
                    'customer_name' => $account->name,
                    'customer_phone' => $phone,
                    'customer_email' => $account->email,
                    'delivery_method' => $deliveryMethod,
                    'delivery_area_id' => $area?->id,
                    'delivery_area_name' => $area?->name,
                    'recipient_name' => $address?->recipient_name,
                    'recipient_phone' => $address?->phone,
                    'address_line' => $address?->address_line,
                    'district' => $address?->district,
                    'city' => $address?->city,
                    'province' => $address?->province,
                    'postal_code' => $address?->postal_code,
                    'address_notes' => $address?->notes,
                    'latitude' => $address?->latitude,
                    'longitude' => $address?->longitude,
                    'subtotal' => $subtotal,
                    'delivery_fee' => $fee,
                    'total' => $total,
                    'payment_method' => $paymentMethod,
                    'payment_due_at' => $paymentMethod->needsProof() ? now()->addHours(OrderSettings::paymentHours()) : null,
                    'customer_notes' => blank($input['notes'] ?? null) ? null : trim((string) $input['notes']),
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                ]);

                // Nomor dari id: unik tanpa menghitung nomor terakhir.
                $order->forceFill(['order_no' => 'ORD-' . now()->format('Ymd') . '-' . str_pad((string) $order->id, 6, '0', STR_PAD_LEFT)])->save();

                foreach ($lines as $line) {
                    $order->items()->create([
                        'product_id' => $line['product_id'],
                        'product_unit_id' => $line['unit']->id,
                        'title' => $line['product']->title,
                        'unit_name' => $line['unit']->unit?->name,
                        'qty' => $line['quantity'],
                        'price' => $line['price'],
                        'cost_price_at_time' => (int) $line['product']->cost_price,
                        'subtotal' => $line['subtotal'],
                    ]);
                }

                $this->history($order, null, $status, OrderStatusHistory::ACTOR_CUSTOMER, null, $account->name, 'Pesanan dibuat');

                // Barang yang dipesan keluar dari keranjang akun.
                $account->cartItems()->whereIn('product_id', $lines->pluck('product_id'))->delete();

                return $order;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($existing = $this->findReplay($account, $idempotencyKey, $hash)) {
                return $existing;
            }

            throw $exception;
        }

        $this->notifyStaff($order, 'Pesanan baru ' . $order->order_no, $order->customer_name . ' · ' . \App\Support\Money::rupiah($order->total));

        return $order;
    }

    // --- Aksi pelanggan ----------------------------------------------------------------------------

    public function uploadProof(Order $order, CustomerAccount $account, UploadedFile $file): Order
    {
        if (! $order->canUploadProof()) {
            throw OrderException::invalidStatus($order->payment_method->needsProof()
                ? "Bukti bayar tidak bisa diunggah karena pesanan sudah {$order->status->label()}."
                : 'Pesanan bayar di tempat tidak memerlukan bukti bayar.');
        }

        $disk = Storage::disk(self::proofDisk());
        $path = $file->storeAs('bukti-bayar/' . $order->id, Str::random(32) . '.' . strtolower($file->guessExtension() ?: $file->getClientOriginalExtension()), self::proofDisk());

        if ($path === false) {
            throw new OrderException('UNGGAH_GAGAL', 'Bukti bayar gagal disimpan. Coba lagi.', 503);
        }

        $old = null;

        try {
            $order = $this->transition(
                $order,
                [OrderStatus::AwaitingPayment, OrderStatus::AwaitingVerification],
                OrderStatus::AwaitingVerification,
                OrderStatusHistory::ACTOR_CUSTOMER,
                null,
                $account->name,
                fn (Order $locked): string => $locked->hasPaymentProof() ? 'Bukti bayar diganti' : 'Bukti bayar diunggah',
                function (Order $locked) use ($path, &$old): array {
                    $old = $locked->payment_proof_path;

                    return ['payment_proof_path' => $path, 'payment_proof_uploaded_at' => now(), 'payment_rejection_reason' => null];
                },
                notifyCustomer: false,
            );
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        if ($old !== null) {
            $disk->delete($old);
        }

        $this->notifyStaff($order, 'Bukti bayar masuk: ' . $order->order_no, 'Periksa dan verifikasi pembayaran ' . \App\Support\Money::rupiah($order->total) . '.');

        return $order;
    }

    public function cancelByCustomer(Order $order, CustomerAccount $account, ?string $reason): Order
    {
        $reason = blank($reason) ? 'Dibatalkan pelanggan' : trim($reason);

        return $this->transition(
            $order,
            [OrderStatus::AwaitingPayment, OrderStatus::AwaitingConfirmation],
            OrderStatus::Cancelled,
            OrderStatusHistory::ACTOR_CUSTOMER,
            null,
            $account->name,
            $reason,
            fn (): array => ['cancelled_at' => now(), 'cancel_reason' => $reason],
            notifyCustomer: false,
            invalidMessage: 'Pesanan ini tidak bisa dibatalkan lagi. Hubungi toko lewat WhatsApp.',
        );
    }

    // --- Aksi staf ---------------------------------------------------------------------------------

    /** Pembayaran transfer/QRIS diterima (juga tanpa bukti di aplikasi, mis. bukti dikirim lewat WhatsApp). */
    public function verifyPayment(Order $order, User $user, ?string $note = null): Order
    {
        if (! $order->payment_method->needsProof()) {
            throw OrderException::invalidStatus('Pesanan bayar di tempat dikonfirmasi, bukan diverifikasi pembayarannya.');
        }

        return $this->process($order, [OrderStatus::AwaitingPayment, OrderStatus::AwaitingVerification], $user, $note ?: 'Pembayaran diterima', [
            'paid_at' => now(),
            'payment_verified_by' => $user->id,
            'payment_rejection_reason' => null,
        ]);
    }

    /** Bukti bayar tidak sesuai: pesanan kembali menunggu pembayaran dengan batas waktu baru. */
    public function rejectPayment(Order $order, User $user, string $reason): Order
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new OrderException('ALASAN_WAJIB', 'Alasan penolakan wajib diisi.');
        }

        return $this->transition($order, [OrderStatus::AwaitingVerification], OrderStatus::AwaitingPayment,
            OrderStatusHistory::ACTOR_STAFF, $user, $user->name, 'Bukti bayar ditolak: ' . $reason,
            fn (): array => [
                'payment_rejection_reason' => $reason,
                'payment_due_at' => now()->addHours(OrderSettings::paymentHours()),
            ]);
    }

    /** Pesanan bayar di tempat diterima toko. */
    public function confirm(Order $order, User $user, ?string $note = null): Order
    {
        return $this->process($order, [OrderStatus::AwaitingConfirmation], $user, $note ?: 'Pesanan dikonfirmasi');
    }

    public function ship(Order $order, User $user, ?string $note = null): Order
    {
        if (! $order->isDelivery()) {
            throw OrderException::invalidStatus('Pesanan ini diambil di toko. Tandai "Siap diambil".');
        }

        $note = blank($note) ? null : trim($note);

        return $this->transition($order, [OrderStatus::Processing], OrderStatus::Shipped,
            OrderStatusHistory::ACTOR_STAFF, $user, $user->name, $note ?? 'Pesanan dikirim',
            fn (): array => ['shipping_note' => $note]);
    }

    public function readyForPickup(Order $order, User $user, ?string $note = null): Order
    {
        if ($order->isDelivery()) {
            throw OrderException::invalidStatus('Pesanan ini diantar. Tandai "Dikirim".');
        }

        $note = blank($note) ? null : trim($note);

        return $this->transition($order, [OrderStatus::Processing], OrderStatus::ReadyForPickup,
            OrderStatusHistory::ACTOR_STAFF, $user, $user->name, $note ?? 'Pesanan siap diambil');
    }

    public function complete(Order $order, User $user): Order
    {
        return $this->transition($order, [OrderStatus::Shipped, OrderStatus::ReadyForPickup], OrderStatus::Completed,
            OrderStatusHistory::ACTOR_STAFF, $user, $user->name, 'Pesanan selesai',
            fn (Order $locked): array => ['completed_at' => now()] + ($locked->paid_at === null ? ['paid_at' => now()] : []));
    }

    /** Batal oleh staf, dari status mana pun sebelum selesai. Stok yang sudah keluar dikembalikan. */
    public function cancelByStaff(Order $order, User $user, string $reason): Order
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new OrderException('ALASAN_WAJIB', 'Alasan pembatalan wajib diisi.');
        }

        $open = array_values(array_filter(OrderStatus::cases(), fn (OrderStatus $s): bool => $s->isOpen()));

        return $this->transition($order, $open, OrderStatus::Cancelled,
            OrderStatusHistory::ACTOR_STAFF, $user, $user->name, $reason,
            function (Order $locked) use ($user, $reason): array {
                if ($locked->stock_deducted_at !== null) {
                    $this->restoreStock($locked, $user, $reason);
                }

                return ['cancelled_at' => now(), 'cancel_reason' => $reason];
            });
    }

    public function updateInternalNotes(Order $order, ?string $notes): Order
    {
        $order->forceFill(['internal_notes' => blank($notes) ? null : trim($notes)])->save();

        return $order;
    }

    /** Batalkan pesanan transfer/QRIS yang lewat batas bayar tanpa bukti. Dijalankan terjadwal. */
    public function cancelOverdue(): int
    {
        $count = 0;

        Order::query()
            ->where('status', OrderStatus::AwaitingPayment)
            ->where('payment_due_at', '<', now())
            ->orderBy('id')
            ->each(function (Order $order) use (&$count): void {
                try {
                    $this->transition($order, [OrderStatus::AwaitingPayment], OrderStatus::Cancelled,
                        OrderStatusHistory::ACTOR_SYSTEM, null, null, 'Batas waktu pembayaran habis',
                        fn (Order $locked): array => $locked->payment_due_at?->isPast()
                            ? ['cancelled_at' => now(), 'cancel_reason' => 'Batas waktu pembayaran habis']
                            : throw OrderException::invalidStatus('Batas waktu sudah diperpanjang.'));
                    $count++;
                } catch (OrderException) {
                    // Status berubah sejak dibaca (mis. bukti baru diunggah): lewati.
                }
            });

        return $count;
    }

    public static function proofDisk(): string
    {
        return (string) config('services.orders.proof_disk', 'local');
    }

    // --- Internal ----------------------------------------------------------------------------------

    /** Masuk status diproses: stok dikurangi dan akun ditautkan ke Pelanggan toko. */
    private function process(Order $order, array $from, User $user, string $note, array $attributes = []): Order
    {
        return $this->transition($order, $from, OrderStatus::Processing, OrderStatusHistory::ACTOR_STAFF, $user, $user->name, $note,
            function (Order $locked) use ($user, $attributes): array {
                $this->deductStock($locked, $user);

                return $attributes + ['stock_deducted_at' => now(), 'customer_id' => $locked->customer_id ?? $this->customerFor($locked)?->id];
            });
    }

    /**
     * @param  array<int, OrderStatus>  $from
     * @param  string|\Closure(Order): string|null  $note
     * @param  (\Closure(Order): array<string, mixed>)|null  $prepare  dijalankan di dalam transaksi setelah status dicek
     */
    private function transition(
        Order $order,
        array $from,
        OrderStatus $to,
        string $actor,
        ?User $user,
        ?string $actorName,
        string|\Closure|null $note,
        ?\Closure $prepare = null,
        bool $notifyCustomer = true,
        ?string $invalidMessage = null,
    ): Order {
        [$order, $previous] = DB::transaction(function () use ($order, $from, $to, $actor, $user, $actorName, $note, $prepare, $invalidMessage): array {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, $from, true)) {
                throw OrderException::invalidStatus($invalidMessage ?? "Pesanan {$locked->order_no} sudah berstatus \"{$locked->status->label()}\". Muat ulang halaman.");
            }

            $previous = $locked->status;
            $noteText = $note instanceof \Closure ? $note($locked) : $note;
            $attributes = $prepare ? $prepare($locked) : [];

            $locked->forceFill(['status' => $to] + $attributes)->save();
            $this->history($locked, $previous, $to, $actor, $user, $actorName, $noteText);

            return [$locked, $previous];
        });

        if ($notifyCustomer && $previous !== $to) {
            $this->notifyCustomer($order);
        }

        return $order;
    }

    private function history(Order $order, ?OrderStatus $from, OrderStatus $to, string $actor, ?User $user, ?string $actorName, ?string $note): void
    {
        $order->histories()->create([
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'actor' => $actor,
            'user_id' => $user?->id,
            'actor_name' => $actorName,
            'note' => $note === null ? null : Str::limit($note, 497),
        ]);
    }

    private function deductStock(Order $order, User $user): void
    {
        foreach ($order->items()->with(['product', 'productUnit'])->get()->sortBy('product_id') as $item) {
            $this->stock->decrease(
                product: $item->product,
                qty: (string) $item->qty,
                type: MovementType::Sale,
                unit: $item->productUnit,
                reference: $order,
                notes: "Pesanan online {$order->order_no}",
                user: $user,
            );
        }
    }

    private function restoreStock(Order $order, User $user, string $reason): void
    {
        foreach ($order->items()->with(['product', 'productUnit'])->get()->sortBy('product_id') as $item) {
            $this->stock->increase(
                product: $item->product,
                qty: (string) $item->qty,
                type: MovementType::SaleCancel,
                unit: $item->productUnit,
                reference: $order,
                notes: "Batal pesanan {$order->order_no}: {$reason}",
                user: $user,
            );
        }
    }

    /**
     * Pesanan pertama yang diproses: akun ditautkan ke Pelanggan toko.
     * - Akun sudah tertaut: pakai itu.
     * - Nomor HP akun terverifikasi dan sama dengan Pelanggan toko aktif yang belum punya akun: tautkan.
     * - Tidak ada yang cocok: buat Pelanggan baru dari data pesanan. Nomor HP pesanan (belum terverifikasi)
     *   tidak pernah dipakai untuk menautkan ke Pelanggan yang sudah ada.
     */
    private function customerFor(Order $order): ?Customer
    {
        $account = $order->customer_account_id ? CustomerAccount::query()->find($order->customer_account_id) : null;

        if (! $account) {
            return null;
        }

        if ($account->customer_id !== null) {
            return $account->customer;
        }

        app(CustomerAuth\CustomerAccountService::class)->linkCustomerByVerifiedPhone($account);

        if ($account->customer_id !== null) {
            return $account->customer;
        }

        $phone = Customer::normalizePhone($order->customer_phone);

        if ($phone !== null && Customer::findByPhone($phone)) {
            return null; // nomor sudah dipakai Pelanggan lain: admin menautkan manual bila memang orang yang sama
        }

        $customer = new Customer([
            'name' => $order->customer_name,
            'phone' => $phone,
            'address' => $order->isDelivery() ? Str::limit((string) $order->addressText(), 497) : null,
            'notes' => "Dari toko online (pesanan {$order->order_no})",
            'is_active' => true,
        ]);
        $customer->forceFill(['from_online_store' => true])->save();

        $account->forceFill(['customer_id' => $customer->id])->save();

        return $customer;
    }

    /** @return array{0: CustomerAddress, 1: DeliveryArea} */
    private function deliveryTarget(CustomerAccount $account, array $input): array
    {
        $address = isset($input['address_id']) ? $account->addresses()->find($input['address_id']) : null;

        if (! $address) {
            throw new OrderException('ALAMAT_TIDAK_DITEMUKAN', 'Pilih alamat pengiriman.', 422);
        }

        $area = isset($input['delivery_area_id'])
            ? DeliveryArea::query()->where('is_active', true)->find($input['delivery_area_id'])
            : null;

        if (! $area) {
            throw new OrderException('AREA_TIDAK_TERSEDIA', 'Area antar tidak tersedia. Pilih area lain.');
        }

        return [$address, $area];
    }

    /**
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     * @return Collection<int, array<string, mixed>>
     */
    private function priceLines(array $items): Collection
    {
        $products = Product::withTrashed()
            ->whereIn('id', collect($items)->pluck('product_id'))
            ->with(array_merge(StorefrontProduct::relations(), ['baseUnit.unit']))
            ->get()
            ->keyBy('id');

        return collect($items)->values()->map(function (array $item) use ($products): array {
            $product = $products->get((int) $item['product_id']);
            $quantity = (int) $item['quantity'];
            $price = (int) ($product?->price ?? 0);

            $reason = match (true) {
                $product === null => 'tidak_ditemukan',
                $product->trashed() => 'dihapus',
                ! $product->is_active => 'nonaktif',
                $product->baseUnit === null => 'nonaktif',
                (float) $product->current_stock <= 0 => 'stok_habis',
                (float) $product->current_stock < $quantity => 'stok_kurang',
                default => null,
            };

            return [
                'product_id' => (int) $item['product_id'],
                'product' => $product,
                'unit' => $product?->baseUnit,
                'quantity' => $quantity,
                'price' => $price,
                'subtotal' => $price * $quantity,
                'reason' => $reason,
            ];
        });
    }

    private function subtotal(Collection $lines): int
    {
        return (int) $lines->where('reason', null)->sum('subtotal');
    }

    /** @return array<int, array{code: string, message: string}> */
    private function lineProblems(Collection $lines): array
    {
        return $lines->filter(fn (array $l): bool => $l['reason'] !== null)->map(function (array $l): array {
            $title = $l['product']?->title ?? 'Produk';

            return match ($l['reason']) {
                'stok_habis' => ['code' => 'STOK_HABIS', 'message' => "Stok {$title} sedang habis."],
                'stok_kurang' => ['code' => 'STOK_TIDAK_CUKUP', 'message' => "Stok {$title} tidak cukup untuk jumlah ini. Kurangi jumlahnya."],
                default => ['code' => 'PRODUK_TIDAK_TERSEDIA', 'message' => "{$title} sudah tidak dijual. Hapus dari keranjang."],
            };
        })->values()->all();
    }

    private function minimumMessage(int $min): string
    {
        return 'Minimal belanja ' . \App\Support\Money::rupiah($min) . ' (belum termasuk ongkir).';
    }

    private function findReplay(CustomerAccount $account, string $key, string $hash): ?Order
    {
        $existing = Order::query()->where('customer_account_id', $account->id)->where('idempotency_key', $key)->first();

        if ($existing && ! hash_equals((string) $existing->request_hash, $hash)) {
            throw new IdempotencyConflictException();
        }

        return $existing;
    }

    /** Lonceng notifikasi di dashboard untuk owner dan admin aktif. Gagal kirim tidak menggagalkan pesanan. */
    private function notifyStaff(Order $order, string $title, string $body): void
    {
        try {
            $users = User::query()->where('is_active', true)->whereIn('role', ['owner', 'admin'])->get();

            if ($users->isEmpty()) {
                return;
            }

            FilamentNotification::make()
                ->title($title)
                ->body($body)
                ->icon('heroicon-o-shopping-bag')
                ->actions([
                    NotificationAction::make('lihat')
                        ->label('Lihat pesanan')
                        ->url(\App\Filament\Resources\OrderResource::getUrl('view', ['record' => $order], panel: 'admin'))
                        ->markAsRead(),
                ])
                ->sendToDatabase($users);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Email ke pelanggan (bila emailnya terverifikasi). Gagal kirim tidak menggagalkan perubahan status. */
    private function notifyCustomer(Order $order): void
    {
        try {
            $account = $order->account;

            if ($account && $account->is_active && ! $account->trashed() && $account->email && $account->email_verified_at) {
                $account->notify(new OrderStatusChanged($order));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
