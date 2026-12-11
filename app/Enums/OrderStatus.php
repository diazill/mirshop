<?php

namespace App\Enums;

/**
 * Alur pesanan online:
 * - transfer/QRIS: menunggu_pembayaran → (bukti diunggah) menunggu_verifikasi → diproses
 * - bayar di tempat: menunggu_konfirmasi → diproses
 * - diproses → dikirim (antar) atau siap_diambil (ambil di toko) → selesai
 * - dibatalkan: dari status mana pun sebelum selesai.
 */
enum OrderStatus: string
{
    case AwaitingPayment = 'menunggu_pembayaran';
    case AwaitingVerification = 'menunggu_verifikasi';
    case AwaitingConfirmation = 'menunggu_konfirmasi';
    case Processing = 'diproses';
    case Shipped = 'dikirim';
    case ReadyForPickup = 'siap_diambil';
    case Completed = 'selesai';
    case Cancelled = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'Menunggu pembayaran',
            self::AwaitingVerification => 'Menunggu verifikasi',
            self::AwaitingConfirmation => 'Menunggu konfirmasi',
            self::Processing => 'Diproses',
            self::Shipped => 'Dikirim',
            self::ReadyForPickup => 'Siap diambil',
            self::Completed => 'Selesai',
            self::Cancelled => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::AwaitingPayment => 'gray',
            self::AwaitingVerification, self::AwaitingConfirmation => 'warning',
            self::Processing => 'info',
            self::Shipped, self::ReadyForPickup => 'primary',
            self::Completed => 'success',
            self::Cancelled => 'danger',
        };
    }

    /** Status yang menunggu tindakan staf (badge menu, dashboard). */
    public static function needsStaffAction(): array
    {
        return [self::AwaitingVerification, self::AwaitingConfirmation, self::Processing];
    }

    /** Pesanan masih berjalan (belum selesai/batal). */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Completed, self::Cancelled], true);
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $s) => [$s->value => $s->label()])->all();
    }
}
