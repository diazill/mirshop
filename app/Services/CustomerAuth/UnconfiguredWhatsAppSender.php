<?php

namespace App\Services\CustomerAuth;

use LogicException;

/** WHATSAPP_DRIVER belum diisi atau tidak dikenal: OTP dijawab 503 OTP_BELUM_TERSEDIA. */
class UnconfiguredWhatsAppSender implements WhatsAppSender
{
    public function available(): bool
    {
        return false;
    }

    public function send(string $phone, string $message): void
    {
        throw new LogicException('Pengirim WhatsApp belum dikonfigurasi.');
    }
}
