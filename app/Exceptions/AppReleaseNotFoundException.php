<?php

namespace App\Exceptions;

class AppReleaseNotFoundException extends BusinessException
{
    public function __construct()
    {
        parent::__construct('Belum ada rilis aplikasi.');
    }

    public function errorCode(): string
    {
        return 'RILIS_TIDAK_ADA';
    }

    public function status(): int
    {
        return 404;
    }
}
