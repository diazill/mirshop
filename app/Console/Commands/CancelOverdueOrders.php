<?php

namespace App\Console\Commands;

use App\Services\OrderService;
use Illuminate\Console\Command;

/** Batalkan pesanan transfer/QRIS yang lewat batas bayar tanpa bukti bayar. Terjadwal tiap 15 menit. */
class CancelOverdueOrders extends Command
{
    protected $signature = 'orders:cancel-overdue';

    protected $description = 'Batalkan pesanan online yang tidak dibayar sampai batas waktu';

    public function handle(OrderService $orders): int
    {
        $count = $orders->cancelOverdue();
        $this->info("{$count} pesanan dibatalkan karena lewat batas bayar.");

        return self::SUCCESS;
    }
}
