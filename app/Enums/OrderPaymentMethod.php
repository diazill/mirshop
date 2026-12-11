<?php

namespace App\Enums;

/** Cara bayar pesanan online. Yang tersedia diatur owner di Pengaturan Toko. */
enum OrderPaymentMethod: string
{
    case Transfer = 'transfer';
    case Qris = 'qris';
    case PayOnDelivery = 'bayar_di_tempat';

    public function label(): string
    {
        return match ($this) {
            self::Transfer => 'Transfer bank',
            self::Qris => 'QRIS',
            self::PayOnDelivery => 'Bayar di tempat',
        };
    }

    /** Transfer dan QRIS dibayar dulu dan butuh bukti; bayar di tempat dibayar saat barang diterima/diambil. */
    public function needsProof(): bool
    {
        return $this !== self::PayOnDelivery;
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $m) => [$m->value => $m->label()])->all();
    }
}
