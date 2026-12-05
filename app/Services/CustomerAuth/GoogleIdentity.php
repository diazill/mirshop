<?php

namespace App\Services\CustomerAuth;

/** Isi id_token Google yang sudah diverifikasi. */
final class GoogleIdentity
{
    public function __construct(
        public readonly string $sub,
        public readonly string $email,
        public readonly ?string $name,
    ) {
    }
}
