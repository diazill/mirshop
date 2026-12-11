<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Faktur {{ $order->order_no }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px; font-family: Arial, Helvetica, sans-serif; color: #1c1917; font-size: 14px; background: #f5f5f4; }
        .page { max-width: 760px; margin: 0 auto; background: #fff; padding: 40px; border-radius: 8px; }
        .head { display: flex; justify-content: space-between; gap: 24px; border-bottom: 2px solid #1c1917; padding-bottom: 16px; margin-bottom: 24px; }
        .store-name { font-size: 20px; font-weight: bold; margin: 0 0 4px; }
        .muted { color: #57534e; }
        h1 { font-size: 22px; margin: 0 0 4px; text-align: right; letter-spacing: .04em; }
        .meta { text-align: right; line-height: 1.6; }
        .cols { display: flex; gap: 32px; margin-bottom: 24px; }
        .cols > div { flex: 1; line-height: 1.6; }
        .label { font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: #78716c; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #57534e; border-bottom: 1px solid #d6d3d1; padding: 8px 6px; }
        td { padding: 8px 6px; border-bottom: 1px solid #e7e5e4; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        .totals { margin-left: auto; width: 300px; }
        .totals td { border: none; padding: 4px 6px; }
        .totals .grand td { border-top: 2px solid #1c1917; font-weight: bold; font-size: 16px; padding-top: 8px; }
        .status { display: inline-block; padding: 2px 8px; border-radius: 4px; background: #e7e5e4; font-size: 12px; font-weight: bold; }
        .foot { margin-top: 32px; font-size: 12px; color: #78716c; text-align: center; }
        .toolbar { max-width: 760px; margin: 0 auto 12px; text-align: right; }
        .toolbar button { padding: 8px 16px; border: 0; border-radius: 6px; background: #d97706; color: #fff; font-weight: bold; cursor: pointer; }
        @media print {
            body { background: #fff; padding: 0; }
            .page { padding: 0; border-radius: 0; }
            .toolbar { display: none; }
        }
    </style>
</head>
<body>
    <div class="toolbar"><button type="button" onclick="window.print()">Cetak / simpan PDF</button></div>

    <div class="page">
        <div class="head">
            <div>
                <p class="store-name">{{ $store['store_name'] }}</p>
                @if ($store['store_address'])<div class="muted">{{ $store['store_address'] }}</div>@endif
                @if ($store['store_phone'] || $store['store_whatsapp'])
                    <div class="muted">{{ collect([$store['store_phone'], $store['store_whatsapp'] ? 'WA ' . $store['store_whatsapp'] : null])->filter()->implode(' · ') }}</div>
                @endif
            </div>
            <div class="meta">
                <h1>FAKTUR</h1>
                <div><strong>{{ $order->order_no }}</strong></div>
                <div>{{ $order->created_at->timezone(\App\Support\StoreProfile::timezone())->format('d/m/Y H:i') }}</div>
                <div><span class="status">{{ $order->status->label() }}</span></div>
            </div>
        </div>

        <div class="cols">
            <div>
                <div class="label">Pembeli</div>
                <strong>{{ $order->customer_name }}</strong><br>
                {{ $order->customer_phone }}
                @if ($order->customer_email)<br>{{ $order->customer_email }}@endif
            </div>
            <div>
                <div class="label">{{ $order->isDelivery() ? 'Dikirim ke' : 'Cara terima' }}</div>
                @if ($order->isDelivery())
                    <strong>{{ $order->recipient_name }}</strong> ({{ $order->recipient_phone }})<br>
                    {{ $order->addressText() }}
                    @if ($order->address_notes)<br><span class="muted">{{ $order->address_notes }}</span>@endif
                    @if ($order->delivery_area_name)<br>Area: {{ $order->delivery_area_name }}@endif
                @else
                    Ambil di toko
                @endif
            </div>
            <div>
                <div class="label">Pembayaran</div>
                {{ $order->payment_method->label() }}<br>
                @if ($order->paid_at)
                    Lunas {{ $order->paid_at->timezone(\App\Support\StoreProfile::timezone())->format('d/m/Y H:i') }}
                @elseif ($order->status === \App\Enums\OrderStatus::Cancelled)
                    Dibatalkan
                @else
                    Belum lunas
                @endif
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Barang</th>
                    <th class="num">Jumlah</th>
                    <th class="num">Harga</th>
                    <th class="num">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($order->items as $item)
                    <tr>
                        <td>{{ $item->title }}</td>
                        <td class="num">{{ \App\Models\Product::formatQty($item->qty) }} {{ $item->unit_name }}</td>
                        <td class="num">{{ $rupiah($item->price) }}</td>
                        <td class="num">{{ $rupiah($item->subtotal) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <table class="totals">
            <tr><td>Subtotal</td><td class="num">{{ $rupiah($order->subtotal) }}</td></tr>
            <tr><td>Ongkir</td><td class="num">{{ $rupiah($order->delivery_fee) }}</td></tr>
            <tr class="grand"><td>Total</td><td class="num">{{ $rupiah($order->total) }}</td></tr>
        </table>

        @if ($order->customer_notes)
            <div><div class="label">Catatan pembeli</div>{{ $order->customer_notes }}</div>
        @endif

        <div class="foot">{{ $store['receipt_footer'] }}</div>
    </div>
</body>
</html>
