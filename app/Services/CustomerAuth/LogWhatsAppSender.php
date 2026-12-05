<?php

namespace App\Services\CustomerAuth;

use Illuminate\Support\Facades\Log;

/**
 * Untuk lokal: pesan ditulis ke log, tidak dikirim. Di produksi tidak tersedia, karena kode OTP
 * tidak boleh tersimpan polos di log server.
 */
class LogWhatsAppSender implements WhatsAppSender
{
    public function available(): bool
    {
        return ! app()->isProduction();
    }

    public function send(string $phone, string $message): void
    {
        Log::info("WhatsApp (lokal, tidak dikirim) ke {$phone}: {$message}");
    }
}
