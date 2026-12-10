<?php

namespace App\Services;

use App\Exceptions\AppReleaseSyncException;
use App\Models\AppRelease;
use App\Support\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Mencatat rilis aplikasi HP dari GitHub Releases: lewat webhook (GitHubWebhookController) atau tarik manual
 * (php artisan app-releases:sync / tombol "Ambil dari GitHub"). Keduanya upsert berdasarkan app + version,
 * jadi kiriman ulang tidak membuat data ganda.
 */
class AppReleaseService
{
    public const SOURCE_WEBHOOK = 'GitHub (webhook)';

    public const SOURCE_SYNC = 'Ambil dari GitHub';

    public static function repo(): string
    {
        return (string) config('services.github.kasir_repo');
    }

    /**
     * Simpan satu rilis dari payload GitHub (bentuk `release` di webhook atau API).
     * Draft, prerelease, dan tag selain vX.Y.Z diabaikan (null).
     *
     * @param  array<string, mixed>  $release
     */
    public function upsert(array $release, string $source, string $app = AppRelease::APP_KASIR): ?AppRelease
    {
        if (! empty($release['draft']) || ! empty($release['prerelease'])) {
            return null;
        }

        $tag = (string) ($release['tag_name'] ?? '');

        if (! preg_match(AppRelease::TAG_PATTERN, $tag, $m)) {
            return null;
        }

        $assets = collect(Arr::wrap($release['assets'] ?? []));
        $arm64 = $assets->first(fn ($a): bool => str_ends_with((string) ($a['name'] ?? ''), '-arm64.apk'));
        $legacy = $assets->first(fn ($a): bool => str_ends_with((string) ($a['name'] ?? ''), '-hp-lama.apk'));
        $version = "{$m[1]}.{$m[2]}.{$m[3]}";

        $attributes = [
            'tag' => $tag,
            'version_major' => (int) $m[1],
            'version_minor' => (int) $m[2],
            'version_patch' => (int) $m[3],
            'notes' => (string) ($release['body'] ?? ''),
            'published_at' => isset($release['published_at']) ? Carbon::parse($release['published_at']) : null,
            'release_url' => $release['html_url'] ?? null,
            'arm64_url' => $arm64['browser_download_url'] ?? null,
            'arm64_size' => isset($arm64['size']) ? (int) $arm64['size'] : null,
            'legacy_url' => $legacy['browser_download_url'] ?? null,
            'legacy_size' => isset($legacy['size']) ? (int) $legacy['size'] : null,
        ];

        return DB::transaction(function () use ($app, $version, $attributes, $source): AppRelease {
            $row = AppRelease::query()->where('app', $app)->where('version', $version)->lockForUpdate()->first();

            if (! $row) {
                $row = AppRelease::query()->create(['app' => $app, 'version' => $version] + $attributes);
                $this->audit('created', $row, $source);

                return $row;
            }

            $row->fill($attributes);
            $changed = array_keys($row->getDirty());

            if ($changed !== []) {
                $row->save(); // is_hidden tidak ikut diubah, jadi rilis yang disembunyikan owner tetap tersembunyi
                $this->audit('updated', $row, $source, ['kolom' => implode(', ', $changed)]);
            }

            return $row;
        });
    }

    /** Rilis dihapus di GitHub: hapus barisnya. */
    public function deleteByTag(string $tag, string $source, string $app = AppRelease::APP_KASIR): bool
    {
        if (! preg_match(AppRelease::TAG_PATTERN, $tag, $m)) {
            return false;
        }

        return DB::transaction(function () use ($app, $m, $source): bool {
            $row = AppRelease::query()->where('app', $app)->where('version', "{$m[1]}.{$m[2]}.{$m[3]}")->first();

            if (! $row) {
                return false;
            }

            $row->delete();
            $this->audit('deleted', $row, $source);

            return true;
        });
    }

    /**
     * Tarik 30 rilis terakhir dari API GitHub (tanpa token, repo public) lalu upsert.
     *
     * @return array{saved: int, ignored: int}
     *
     * @throws AppReleaseSyncException
     */
    public function syncFromGitHub(): array
    {
        $repo = self::repo();

        if (! preg_match('#^[\w.-]+/[\w.-]+$#', $repo)) {
            throw new AppReleaseSyncException('Repo aplikasi kasir belum diatur (GITHUB_KASIR_REPO).');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'mirshop-dashboard'])
                ->timeout(15)
                ->get("https://api.github.com/repos/{$repo}/releases", ['per_page' => 30]);
        } catch (ConnectionException) {
            throw new AppReleaseSyncException('Tidak bisa terhubung ke GitHub. Coba lagi beberapa saat lagi.');
        }

        if (in_array($response->status(), [403, 429], true)) {
            $reset = (int) $response->header('X-RateLimit-Reset');
            $wait = $reset > 0 ? ' Coba lagi setelah ' . Carbon::createFromTimestamp($reset)->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE) . '.' : ' Coba lagi nanti.';

            throw new AppReleaseSyncException('Batas akses GitHub tercapai.' . $wait);
        }

        if ($response->status() === 404) {
            throw new AppReleaseSyncException("Repo {$repo} tidak ditemukan di GitHub, atau bukan repo public.");
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new AppReleaseSyncException("GitHub menjawab dengan kesalahan (HTTP {$response->status()}). Coba lagi nanti.");
        }

        $saved = 0;
        $ignored = 0;

        foreach ($response->json() as $release) {
            is_array($release) && $this->upsert($release, self::SOURCE_SYNC) ? $saved++ : $ignored++;
        }

        return ['saved' => $saved, 'ignored' => $ignored];
    }

    /** @param  array<string, mixed>  $context */
    private function audit(string $action, AppRelease $release, string $source, array $context = []): void
    {
        AuditLogger::record(
            action: $action,
            subjectType: 'app_release',
            subjectId: $release->id,
            subjectLabel: $release->auditLabel(),
            // Webhook tidak punya pengguna login: "oleh" ditampilkan di kolom Oleh audit log.
            context: array_filter(['oleh' => $source === self::SOURCE_WEBHOOK ? 'GitHub' : null, 'sumber' => $source, 'tag' => $release->tag]) + $context,
        );
    }
}
