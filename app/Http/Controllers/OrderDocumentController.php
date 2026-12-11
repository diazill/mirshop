<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderService;
use App\Support\Money;
use App\Support\StoreProfile;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Faktur cetak dan bukti bayar pesanan online, untuk staf yang login di dashboard (route panel admin). */
class OrderDocumentController extends Controller
{
    public function invoice(Order $order): View
    {
        $order->load('items');

        return view('orders.invoice', [
            'order' => $order,
            'store' => StoreProfile::all(),
            'rupiah' => fn ($amount): string => Money::rupiah($amount),
        ]);
    }

    public function proof(Order $order): StreamedResponse
    {
        $disk = Storage::disk(OrderService::proofDisk());

        abort_unless($order->payment_proof_path && $disk->exists($order->payment_proof_path), 404);

        return $disk->response($order->payment_proof_path, null, ['Cache-Control' => 'private, no-store']);
    }
}
