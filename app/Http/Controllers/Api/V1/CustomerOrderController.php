<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Exceptions\OrderException;
use App\Http\Controllers\Controller;
use App\Models\CustomerAccount;
use App\Models\CustomerCartItem;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\OrderSettings;
use App\Support\PhoneNumber;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pesanan toko online.
 *
 * Alur: `GET /checkout/options` → `POST /checkout/preview` (hitung ulang tiap kali isian berubah) →
 * `POST /orders` → bayar → `POST /orders/{id}/payment-proof` (transfer/QRIS).
 *
 * Status (`status`): `menunggu_pembayaran`, `menunggu_verifikasi`, `menunggu_konfirmasi` (bayar di tempat),
 * `diproses`, `dikirim`, `siap_diambil`, `selesai`, `dibatalkan`. Tampilkan `status_label` apa adanya.
 * Pesanan transfer/QRIS yang tidak dibayar sampai `payment.due_at` dibatalkan otomatis.
 * Pesanan milik akun lain dijawab 404.
 */
#[Group('Akun pelanggan: pesanan', 'Checkout dan pesanan toko online', weight: 9)]
class CustomerOrderController extends Controller
{
    public function __construct(private readonly OrderService $orders)
    {
    }

    /**
     * Pilihan checkout.
     *
     * Cara terima barang (`antar`/`ambil`), area antar beserta ongkir, cara bayar beserta tujuan pembayarannya
     * (rekening bank / gambar QRIS), minimal belanja, dan lama batas bayar (jam). `enabled: false` = toko sedang
     * tidak menerima pesanan online: sembunyikan tombol checkout dan arahkan ke WhatsApp.
     */
    public function options(): JsonResponse
    {
        return response()->json(['data' => OrderSettings::checkoutOptions()]);
    }

    /**
     * Hitung checkout.
     *
     * Tidak membuat pesanan. Mengembalikan harga terbaru per item, subtotal, ongkir (`null` bila area belum
     * dipilih), total, dan `problems` (mis. `STOK_HABIS`, `STOK_TIDAK_CUKUP`, `PRODUK_TIDAK_TERSEDIA`,
     * `MINIMAL_BELANJA`, `AREA_TIDAK_TERSEDIA`, `PESANAN_DITUTUP`). Pesanan bisa dibuat bila `problems` kosong.
     * `items[].reason`: `stok_habis`, `stok_kurang`, `nonaktif`, `dihapus`, `tidak_ditemukan`.
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(strict: false), $this->messages());

        return response()->json(['data' => $this->orders->quote($request->user(), $data)]);
    }

    /**
     * Buat pesanan.
     *
     * Wajib header `Idempotency-Key` (UUID baru per tombol "Buat pesanan"): kirim ulang dengan kunci yang sama
     * mengembalikan pesanan yang sama (200), bukan pesanan kedua. Kirim `expected_total` (total yang dilihat
     * pembeli): bila harga/ongkir berubah → 409 `TOTAL_BERUBAH` dengan total baru di `details`.
     * `antar` wajib `address_id` dan `delivery_area_id`; `ambil` memakai `contact_phone` atau nomor HP akun.
     * Produk yang dipesan dikeluarkan dari keranjang akun.
     *
     * Error: 503 `PESANAN_DITUTUP`; 422 `PRODUK_BERMASALAH` (`details.items[]`: `product_id`, `reason`),
     * `MINIMAL_BELANJA`, `ALAMAT_TIDAK_DITEMUKAN`, `AREA_TIDAK_TERSEDIA`, `PENGIRIMAN_TIDAK_TERSEDIA`,
     * `METODE_BAYAR_TIDAK_TERSEDIA`, `HP_DIPERLUKAN`; 409 `TOTAL_BERUBAH`, `IDEMPOTENCY_KEY_BENTROK`.
     */
    #[HeaderParameter('Idempotency-Key', 'UUID unik per pesanan, dibuat toko online. Wajib.', required: true, example: '1f0c8a52-9a3e-4d1b-8f7e-2a6c4b9d0e13')]
    public function store(Request $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');

        if ($key === '' || strlen($key) > 100) {
            return response()->json([
                'code' => 'IDEMPOTENCY_KEY_WAJIB',
                'message' => 'Header Idempotency-Key wajib diisi (maks. 100 karakter), satu nilai unik per pesanan.',
            ], 400);
        }

        $data = $request->validate($this->rules(strict: true), $this->messages());
        $order = $this->orders->create($request->user(), $data, $key);

        return response()->json(['data' => $this->detail($order)], $order->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Daftar pesanan.
     *
     * Terbaru dulu, 20 per halaman. Filter `status` opsional: satu status, atau `berjalan` (belum selesai/batal).
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...array_keys(OrderStatus::options()), 'berjalan'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        /** @var CustomerAccount $account */
        $account = $request->user();

        $page = Order::query()
            ->where('customer_account_id', $account->id)
            ->when($data['status'] ?? null, fn ($q, string $status) => $status === 'berjalan'
                ? $q->whereNotIn('status', [OrderStatus::Completed, OrderStatus::Cancelled])
                : $q->where('status', $status))
            ->with(['items.product.images'])
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn (Order $order): array => $order->toApiSummary())->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Detail pesanan.
     *
     * Termasuk `timeline` (riwayat status), `payment.instructions` (tujuan pembayaran, selama belum dibayar),
     * `can_cancel`, dan `can_upload_proof`.
     */
    public function show(Request $request, int $order): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->own($request, $order))]);
    }

    /**
     * Unggah bukti bayar.
     *
     * `multipart/form-data`, field `proof`: JPG/PNG/WebP/PDF maks. 5 MB. Boleh diganti selama belum diverifikasi.
     * Status menjadi `menunggu_verifikasi`. Pesanan bayar di tempat atau yang sudah diverifikasi → 409 `STATUS_TIDAK_SESUAI`.
     */
    public function uploadProof(Request $request, int $order): JsonResponse
    {
        $request->validate(
            ['proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120']],
            ['proof.max' => 'Ukuran bukti bayar maksimal 5 MB.', 'proof.mimes' => 'Bukti bayar harus berupa foto (JPG/PNG/WebP) atau PDF.'],
        );

        $updated = $this->orders->uploadProof($this->own($request, $order), $request->user(), $request->file('proof'));

        return response()->json(['data' => $this->detail($updated)]);
    }

    /**
     * Lihat bukti bayar.
     *
     * File bukti bayar yang sudah diunggah pembeli (untuk pratinjau). Belum ada → 404.
     */
    public function proof(Request $request, int $order): StreamedResponse|JsonResponse
    {
        $own = $this->own($request, $order);
        $disk = Storage::disk(OrderService::proofDisk());

        if (! $own->payment_proof_path || ! $disk->exists($own->payment_proof_path)) {
            return response()->json(['code' => 'TIDAK_DITEMUKAN', 'message' => 'Bukti bayar belum diunggah.'], 404);
        }

        return $disk->response($own->payment_proof_path, null, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Batalkan pesanan.
     *
     * Hanya selama `can_cancel` (belum membayar / belum dikonfirmasi toko). Setelah itu → 409 `STATUS_TIDAK_SESUAI`.
     */
    public function cancel(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        $updated = $this->orders->cancelByCustomer($this->own($request, $order), $request->user(), $data['reason'] ?? null);

        return response()->json(['data' => $this->detail($updated)]);
    }

    private function own(Request $request, int $id): Order
    {
        $order = Order::query()->where('customer_account_id', $request->user()->id)->find($id);

        if (! $order) {
            throw new OrderException('TIDAK_DITEMUKAN', 'Pesanan tidak ditemukan.', 404);
        }

        return $order;
    }

    private function detail(Order $order): array
    {
        return $order->fresh(['items.product.images', 'histories'])->toApi();
    }

    private function rules(bool $strict): array
    {
        $required = $strict ? 'required' : 'nullable';

        return [
            'items' => ['required', 'array', 'min:1', 'max:' . CustomerCartItem::MAX_ITEMS],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:' . CustomerCartItem::MAX_QUANTITY],
            'delivery_method' => [$required, Rule::in([Order::DELIVERY, Order::PICKUP])],
            'address_id' => [$strict ? 'required_if:delivery_method,' . Order::DELIVERY : 'nullable', 'nullable', 'integer'],
            'delivery_area_id' => [$strict ? 'required_if:delivery_method,' . Order::DELIVERY : 'nullable', 'nullable', 'integer'],
            'payment_method' => [$required, Rule::enum(OrderPaymentMethod::class)],
            'contact_phone' => ['nullable', 'string', 'max:30', PhoneNumber::rule()],
            'notes' => ['nullable', 'string', 'max:500'],
            'expected_total' => ['nullable', 'integer', 'min:0'],
        ];
    }

    private function messages(): array
    {
        return [
            'items.required' => 'Keranjang kosong.',
            'items.min' => 'Keranjang kosong.',
            'items.*.product_id.distinct' => 'Produk yang sama dikirim lebih dari sekali.',
            'items.*.quantity.max' => 'Jumlah per produk maksimal ' . CustomerCartItem::MAX_QUANTITY . '.',
            'delivery_method.required' => 'Pilih cara terima barang.',
            'payment_method.required' => 'Pilih cara bayar.',
            'address_id.required_if' => 'Pilih alamat pengiriman.',
            'delivery_area_id.required_if' => 'Pilih area antar.',
        ];
    }
}
