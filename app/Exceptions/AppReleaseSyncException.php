<?php

namespace App\Exceptions;

use RuntimeException;

/** "Ambil dari GitHub" gagal (rate limit, repo salah, GitHub tidak bisa dihubungi). Pesannya aman ditampilkan ke owner. */
class AppReleaseSyncException extends RuntimeException
{
}
