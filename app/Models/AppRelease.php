<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Satu rilis aplikasi HP dari GitHub Releases (diisi webhook atau "Ambil dari GitHub").
 * Rilis baru dan yang dihapus dicatat oleh AppReleaseService; di sini hanya sembunyikan/tampilkan oleh owner.
 */
class AppRelease extends Model
{
    use Auditable;

    public const APP_KASIR = 'kasir';

    public const APP_NAMES = [self::APP_KASIR => 'MIR Kasir'];

    /** vX.Y.Z → [X, Y, Z]. */
    public const TAG_PATTERN = '/^v(\d{1,6})\.(\d{1,6})\.(\d{1,6})$/';

    protected $fillable = [
        'app',
        'version',
        'version_major',
        'version_minor',
        'version_patch',
        'tag',
        'notes',
        'published_at',
        'release_url',
        'arm64_url',
        'arm64_size',
        'legacy_url',
        'legacy_size',
        'is_hidden',
    ];

    protected $attributes = ['is_hidden' => false];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'arm64_size' => 'integer',
            'legacy_size' => 'integer',
            'is_hidden' => 'boolean',
            'version_major' => 'integer',
            'version_minor' => 'integer',
            'version_patch' => 'integer',
        ];
    }

    public function auditEvents(): array
    {
        return ['updated'];
    }

    public function auditedFields(): array
    {
        return ['is_hidden'];
    }

    public function auditLabel(): string
    {
        return (self::APP_NAMES[$this->app] ?? $this->app) . ' ' . $this->version;
    }

    /** @param  Builder<self>  $query */
    public function scopeNewestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('version_major')->orderByDesc('version_minor')->orderByDesc('version_patch');
    }

    /** Rilis tertinggi yang tidak disembunyikan. */
    public static function latestVisible(string $app): ?self
    {
        return static::query()->where('app', $app)->where('is_hidden', false)->newestFirst()->first();
    }

    /** 29200000 → "29,2 MB" (MB = 1.000.000 byte, sama seperti yang ditampilkan Android). */
    public static function formatSize(?int $bytes): ?string
    {
        return $bytes === null ? null : number_format($bytes / 1_000_000, 1, ',', '.') . ' MB';
    }

    /** Catatan perubahan (Markdown) sebagai HTML aman: HTML mentah di-escape, link berbahaya dibuang. */
    public function notesHtml(): string
    {
        return (string) Str::markdown((string) $this->notes, [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }

    /** Bentuk API GET /v1/app/kasir/latest. */
    public function toApi(): array
    {
        return [
            'version' => $this->version,
            'notes' => (string) $this->notes,
            'published_at' => $this->published_at?->toIso8601String(),
            'release_url' => $this->release_url,
            'downloads' => [
                'arm64' => $this->arm64_url ? ['url' => $this->arm64_url, 'size' => $this->arm64_size] : null,
                'legacy' => $this->legacy_url ? ['url' => $this->legacy_url, 'size' => $this->legacy_size] : null,
            ],
        ];
    }
}
