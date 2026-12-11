<?php

namespace App\Notifications;

use App\Enums\OrderStatus;
use App\Models\CustomerAccount;
use App\Models\Order;
use App\Support\Money;
use App\Support\StorefrontLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email ke pembeli saat status pesanannya diubah toko. Tautan ke halaman pesanan di toko online. */
class OrderStatusChanged extends Notification
{
    public function __construct(public readonly Order $order)
    {
    }

    public function via(CustomerAccount $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(CustomerAccount $notifiable): MailMessage
    {
        $order = $this->order;
        $store = StorefrontLinks::storeName();

        $intro = match ($order->status) {
            OrderStatus::AwaitingPayment => 'Bukti bayar pesanan ' . $order->order_no . ' belum bisa kami terima'
                . ($order->payment_rejection_reason ? ': ' . $order->payment_rejection_reason : '') . '. Silakan unggah bukti bayar yang benar.',
            OrderStatus::Processing => "Pesanan {$order->order_no} sedang kami siapkan.",
            OrderStatus::Shipped => "Pesanan {$order->order_no} sedang diantar." . ($order->shipping_note ? " Catatan: {$order->shipping_note}." : ''),
            OrderStatus::ReadyForPickup => "Pesanan {$order->order_no} sudah siap diambil di toko.",
            OrderStatus::Completed => "Pesanan {$order->order_no} selesai. Terima kasih sudah berbelanja.",
            OrderStatus::Cancelled => "Pesanan {$order->order_no} dibatalkan" . ($order->cancel_reason ? ": {$order->cancel_reason}" : '') . '.',
            default => "Status pesanan {$order->order_no}: {$order->status->label()}.",
        };

        return (new MailMessage())
            ->subject("Pesanan {$order->order_no}: {$order->status->label()}")
            ->view(['mail.customer-link', 'mail.customer-link-text'], [
                'storeName' => $store,
                'heading' => $order->status->label(),
                'name' => $notifiable->name,
                'intro' => $intro,
                'action' => 'Lihat pesanan',
                'url' => StorefrontLinks::order($order),
                'outro' => 'Total pesanan ' . Money::rupiah($order->total) . '. Ada pertanyaan? Balas lewat WhatsApp toko.',
            ]);
    }
}
