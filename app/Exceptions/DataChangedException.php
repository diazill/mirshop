<?php

namespace App\Exceptions;

/**
 * Data sudah diubah orang lain sejak dibuka di HP. details: {field: nilai sekarang} untuk field yang bentrok,
 * agar aplikasi bisa menampilkan nilai terbaru dan pengguna memutuskan ulang.
 */
class DataChangedException extends BusinessException
{
    /** @param  array<string, mixed>  $current */
    public function __construct(public readonly array $current)
    {
        parent::__construct('Data barang sudah diubah orang lain. Muat ulang lalu ulangi perubahan.');
    }

    public function errorCode(): string
    {
        return 'DATA_SUDAH_BERUBAH';
    }

    public function status(): int
    {
        return 409;
    }

    public function details(): array
    {
        return $this->current;
    }
}
