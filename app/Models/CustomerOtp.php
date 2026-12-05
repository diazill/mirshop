<?php

namespace App\Models;

use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Kode OTP WhatsApp. Kode hanya disimpan sebagai hash. Dibersihkan sehari setelah kedaluwarsa (model:prune). */
class CustomerOtp extends Model
{
    use MassPrunable;

    public const PURPOSE_LOGIN = 'login';
    public const PURPOSE_CHANGE_PHONE = 'ganti_hp';
    public const PURPOSE_DELETE_ACCOUNT = 'hapus_akun';

    public const TTL_MINUTES = 5;
    public const MAX_ATTEMPTS = 5;

    protected $fillable = ['phone', 'code_hash', 'purpose', 'customer_account_id', 'expires_at'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subDay());
    }
}
