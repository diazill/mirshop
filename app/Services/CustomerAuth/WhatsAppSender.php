<?php

namespace App\Services\CustomerAuth;

/**
 * Pengirim pesan WhatsApp (OTP). Implementasi dipilih lewat config services.whatsapp.driver.
 * Tambahkan driver baru (Fonnte, Wablas, WhatsApp Cloud API, …) setelah owner memilih layanannya.
 */
interface WhatsAppSender
{
    /** @return bool false bila layanan belum dikonfigurasi (OTP tidak bisa dipakai) */
    public function available(): bool;

    /**
     * @param  string  $phone  format 628xxx
     *
     * @throws \Throwable bila pengiriman gagal
     */
    public function send(string $phone, string $message): void;
}
