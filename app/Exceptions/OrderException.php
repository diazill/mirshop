<?php

namespace App\Exceptions;

/** Error pesanan online: {code, message, details}. Pesan boleh ditampilkan apa adanya oleh toko online. */
class OrderException extends BusinessException
{
    /** @param  array<string, mixed>  $details_ */
    public function __construct(
        private readonly string $code_,
        string $message,
        private readonly int $status_ = 422,
        private readonly array $details_ = [],
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->code_;
    }

    public function status(): int
    {
        return $this->status_;
    }

    public function details(): array
    {
        return $this->details_;
    }

    public static function closed(): self
    {
        return new self('PESANAN_DITUTUP', 'Toko sedang tidak menerima pesanan online. Hubungi toko lewat WhatsApp.', 503);
    }

    public static function invalidStatus(string $message): self
    {
        return new self('STATUS_TIDAK_SESUAI', $message, 409);
    }
}
