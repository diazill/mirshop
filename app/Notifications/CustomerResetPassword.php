<?php

namespace App\Notifications;

use App\Models\CustomerAccount;
use App\Support\StorefrontLinks;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Email reset kata sandi akun toko online. Tautan mengarah ke halaman /akun/reset-sandi di toko online. */
class CustomerResetPassword extends Notification
{
    public function __construct(public readonly string $token)
    {
    }

    public function via(CustomerAccount $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(CustomerAccount $notifiable): MailMessage
    {
        $store = StorefrontLinks::storeName();
        $minutes = (int) config('auth.passwords.customer_accounts.expire', 60);

        return (new MailMessage())
            ->subject("Atur ulang kata sandi akun {$store}")
            ->view(['mail.customer-link', 'mail.customer-link-text'], [
                'storeName' => $store,
                'heading' => 'Atur ulang kata sandi',
                'name' => $notifiable->name,
                'intro' => 'Kami menerima permintaan untuk mengatur ulang kata sandi akun Anda.',
                'action' => 'Buat kata sandi baru',
                'url' => StorefrontLinks::passwordReset($this->token, (string) $notifiable->email),
                'outro' => "Tautan berlaku {$minutes} menit. Kalau Anda tidak memintanya, abaikan email ini; kata sandi Anda tidak berubah.",
            ]);
    }
}
