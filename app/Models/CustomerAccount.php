<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Notifications\CustomerResetPassword;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Akun pelanggan toko online. Terpisah dari User (staf) dan Customer (pelanggan toko dari kasir).
 * Token Sanctum milik model ini hanya diterima di route /customer/*; route staf menolaknya.
 *
 * Cara masuk: email + kata sandi, akun Google (google_id), atau nomor HP + OTP WhatsApp.
 * Minimal satu cara masuk harus tetap berfungsi (lihat loginMethodCount()).
 */
class CustomerAccount extends Authenticatable implements CanResetPasswordContract
{
    use Auditable, CanResetPassword, HasApiTokens, Notifiable, SoftDeletes;

    /** Masa berlaku token login toko online. */
    public const TOKEN_DAYS = 30;

    public const TOKEN_NAME = 'toko-online';

    /** Pengganti nama pada akun yang sudah dihapus (kolom name tidak boleh null). */
    public const DELETED_NAME = 'Akun dihapus';

    /** Kolom yang dikosongkan saat akun dihapus, selain name dan is_active. */
    public const PERSONAL_FIELDS = [
        'email',
        'email_verified_at',
        'phone',
        'phone_verified_at',
        'password',
        'remember_token',
        'google_id',
        'customer_id',
        'last_login_at',
    ];

    protected $fillable = [
        'name',
        'email',
        'email_verified_at',
        'phone',
        'phone_verified_at',
        'password',
        'google_id',
        'is_active',
        'last_login_at',
    ];

    protected $hidden = ['password', 'remember_token', 'google_id'];

    /** Sama dengan default kolom, supaya akun yang baru dibuat langsung terbaca aktif tanpa refresh. */
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'age_confirmed_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    // --- Audit -------------------------------------------------------------------------------------

    /** Pendaftaran tidak dicatat (sering); yang dicatat: tautan ke Pelanggan toko, nonaktif, ganti cara masuk, hapus. */
    public function auditEvents(): array
    {
        return ['updated', 'deleted'];
    }

    public function auditedFields(): array
    {
        return ['email', 'phone', 'password', 'google_id', 'customer_id', 'is_active'];
    }

    public function maskedAuditFields(): array
    {
        return ['password', 'google_id'];
    }

    public function auditLabel(): string
    {
        return trim($this->name . ' (' . ($this->email ?: $this->phone ?: '#' . $this->id) . ')');
    }

    // --- Atribut -----------------------------------------------------------------------------------

    public function setEmailAttribute(?string $value): void
    {
        $this->attributes['email'] = filled($value) ? mb_strtolower(trim($value)) : null;
    }

    public function setNameAttribute(?string $value): void
    {
        $this->attributes['name'] = $value === null ? null : trim(preg_replace('/\s+/', ' ', $value));
    }

    public static function findByEmail(?string $email): ?self
    {
        return filled($email) ? static::query()->where('email', mb_strtolower(trim($email)))->first() : null;
    }

    /** Akun terhapus yang data pribadinya belum dikosongkan. */
    public function scopeDeletedWithPersonalData(Builder $query): Builder
    {
        return $query->onlyTrashed()->where(function (Builder $q): void {
            $q->where('name', '!=', self::DELETED_NAME)->orWhere('is_active', true);

            foreach (self::PERSONAL_FIELDS as $field) {
                $q->orWhereNotNull($field);
            }
        });
    }

    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    /** Cara masuk yang masih berfungsi. Kata sandi hanya berguna bila ada email untuk login. */
    public function loginMethodCount(): int
    {
        return (int) ($this->hasPassword() && $this->email !== null)
            + (int) ($this->google_id !== null)
            + (int) ($this->phone !== null && $this->phone_verified_at !== null);
    }

    /** Bentuk `account` di API toko online. Harga langganan dan batas bon tidak dikirim. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified' => $this->email !== null && $this->email_verified_at !== null,
            'phone' => $this->phone,
            'phone_verified' => $this->phone !== null && $this->phone_verified_at !== null,
            'has_password' => $this->hasPassword(),
            'google_linked' => $this->google_id !== null,
            'is_member' => $this->customer_id !== null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    // --- Notifikasi --------------------------------------------------------------------------------

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new CustomerResetPassword($token));
    }

    /** Hanya email; akun tanpa email tidak menerima notifikasi email. */
    public function routeNotificationForMail(): ?string
    {
        return $this->email;
    }

    // --- Relasi ------------------------------------------------------------------------------------

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<CustomerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /** @return HasMany<CustomerCartItem, $this> */
    public function cartItems(): HasMany
    {
        return $this->hasMany(CustomerCartItem::class);
    }
}
