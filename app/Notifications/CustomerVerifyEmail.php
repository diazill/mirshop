<?php

namespace App\Notifications;

use App\Models\CustomerAccount;
use App\Support\StorefrontLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email verifikasi untuk akun toko online. Tautan mengarah ke halaman /akun/verifikasi-email di toko online. */
class CustomerVerifyEmail extends Notification
{
    public function via(CustomerAccount $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(CustomerAccount $notifiable): MailMessage
    {
        $store = StorefrontLinks::storeName();

        return (new MailMessage())
            ->subject("Verifikasi email akun {$store}")
            ->view(['mail.customer-link', 'mail.customer-link-text'], [
                'storeName' => $store,
                'heading' => 'Verifikasi email Anda',
                'name' => $notifiable->name,
                'intro' => 'Klik tombol di bawah untuk memastikan email ini milik Anda.',
                'action' => 'Verifikasi email',
                'url' => StorefrontLinks::emailVerification($notifiable),
                'outro' => 'Tautan berlaku 24 jam. Kalau Anda tidak merasa mendaftar, abaikan email ini.',
            ]);
    }
}
