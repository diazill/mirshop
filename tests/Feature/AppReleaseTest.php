<?php

namespace Tests\Feature;

use App\Filament\Pages\AppReleases;
use App\Models\AppRelease;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AppReleaseService;
use App\Support\QrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AppReleaseTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'rahasia-webhook-tes';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.github.webhook_secret' => self::SECRET, 'services.github.kasir_repo' => 'diazill/mir-kasir']);
    }

    // --- Webhook -------------------------------------------------------------------------------

    public function test_signed_release_webhook_is_saved_once_and_audited_as_github(): void
    {
        $this->webhook('ping', ['zen' => 'Keep it simple.'])->assertOk()->assertExactJson(['ok' => true]);

        $payload = $this->payload('v1.1.0');
        $this->webhook('release', $payload)->assertOk()->assertJsonPath('version', '1.1.0');
        $this->webhook('release', $payload)->assertOk(); // kiriman ulang

        $release = AppRelease::query()->sole();
        $this->assertSame('v1.1.0', $release->tag);
        $this->assertSame('kasir', $release->app);
        $this->assertSame("**Mode Kasir**\n- Bayar tunai tersimpan", $release->notes);
        $this->assertSame('https://github.com/diazill/mir-kasir/releases/download/v1.1.0/mir-kasir-1.1.0-arm64.apk', $release->arm64_url);
        $this->assertSame(29200000, $release->arm64_size);
        $this->assertSame(24600000, $release->legacy_size);
        $this->assertFalse($release->is_hidden);

        $log = AuditLog::query()->where('subject_type', 'app_release')->sole();
        $this->assertSame('created', $log->action);
        $this->assertSame('MIR Kasir 1.1.0', $log->subject_label);
        $this->assertSame('GitHub', $log->context['oleh']);
        $this->assertNull($log->user_id);

        // Catatan diedit di GitHub: diperbarui, rilis yang disembunyikan owner tetap tersembunyi.
        $release->update(['is_hidden' => true]);
        $payload['action'] = 'edited';
        $payload['release']['body'] = 'Catatan baru';
        $this->webhook('release', $payload)->assertOk();
        $this->assertSame('Catatan baru', $release->fresh()->notes);
        $this->assertTrue($release->fresh()->is_hidden);
    }

    public function test_webhook_without_valid_signature_is_rejected_and_saves_nothing(): void
    {
        $body = json_encode($this->payload('v1.1.0'));

        $this->call('POST', '/api/v1/webhooks/github', [], [], [], $this->headers('release'), $body)->assertUnauthorized();

        $this->call('POST', '/api/v1/webhooks/github', [], [], [], $this->headers('release') + [
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'secret-lain'),
        ], $body)->assertUnauthorized();

        // Body diubah setelah ditandatangani.
        $this->call('POST', '/api/v1/webhooks/github', [], [], [], $this->headers('release') + [
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
        ], str_replace('1.1.0', '9.9.9', $body))->assertUnauthorized();

        // Secret belum diisi di server: semua ditolak.
        config(['services.github.webhook_secret' => '']);
        $this->webhook('release', $this->payload('v1.1.0'), secret: '')->assertUnauthorized();

        $this->assertSame(0, AppRelease::query()->count());
    }

    public function test_draft_prerelease_other_repo_and_bad_tag_are_ignored_and_deleted_removes(): void
    {
        $this->webhook('release', $this->payload('v1.2.0', draft: true))->assertStatus(202);
        $this->webhook('release', $this->payload('v1.2.0', prerelease: true))->assertStatus(202);
        $this->webhook('release', $this->payload('v1.2.0', repo: 'orang/lain'))->assertStatus(202);
        $this->webhook('release', $this->payload('1.2.0'))->assertStatus(202);
        $this->webhook('release', $this->payload('v1.2.0-beta'))->assertStatus(202);
        $this->webhook('push', ['ref' => 'refs/heads/main'])->assertStatus(202);
        $this->assertSame(0, AppRelease::query()->count());

        $this->webhook('release', $this->payload('v1.2.0'))->assertOk();
        $this->webhook('release', $this->payload('v1.2.0', action: 'deleted', repo: 'orang/lain'))->assertStatus(202);
        $this->assertSame(1, AppRelease::query()->count());

        $this->webhook('release', $this->payload('v1.2.0', action: 'deleted'))->assertOk()->assertJsonPath('deleted', true);
        $this->assertSame(0, AppRelease::query()->count());
        $this->assertSame(['created', 'deleted'], AuditLog::query()->where('subject_type', 'app_release')->orderBy('id')->pluck('action')->all());
    }

    public function test_webhook_body_over_one_megabyte_is_rejected(): void
    {
        $payload = $this->payload('v1.1.0');
        $payload['release']['body'] = str_repeat('a', 1_100_000);

        $this->webhook('release', $payload)->assertStatus(413);
        $this->assertSame(0, AppRelease::query()->count());
    }

    // --- API aplikasi ---------------------------------------------------------------------------

    public function test_latest_api_uses_numeric_version_order_skips_hidden_and_has_exact_shape(): void
    {
        $token = $this->user('kasir')->createToken('hp')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/app/kasir/latest')
            ->assertNotFound()
            ->assertJsonPath('code', 'RILIS_TIDAK_ADA');

        $service = app(AppReleaseService::class);
        $service->upsert($this->payload('v1.9.0')['release'], AppReleaseService::SOURCE_SYNC);
        $service->upsert($this->payload('v1.10.0')['release'], AppReleaseService::SOURCE_SYNC);
        $service->upsert($this->payload('v1.2.0', legacy: false)['release'], AppReleaseService::SOURCE_SYNC);

        $this->withToken($token)->getJson('/api/v1/app/kasir/latest')
            ->assertOk()
            ->assertExactJson(['data' => [
                'version' => '1.10.0',
                'notes' => "**Mode Kasir**\n- Bayar tunai tersimpan",
                'published_at' => '2026-12-07T10:15:00+00:00',
                'release_url' => 'https://github.com/diazill/mir-kasir/releases/tag/v1.10.0',
                'downloads' => [
                    'arm64' => ['url' => 'https://github.com/diazill/mir-kasir/releases/download/v1.10.0/mir-kasir-1.10.0-arm64.apk', 'size' => 29200000],
                    'legacy' => ['url' => 'https://github.com/diazill/mir-kasir/releases/download/v1.10.0/mir-kasir-1.10.0-hp-lama.apk', 'size' => 24600000],
                ],
            ]]);

        AppRelease::query()->where('version', '1.10.0')->update(['is_hidden' => true]);
        $this->withToken($token)->getJson('/api/v1/app/kasir/latest')->assertOk()->assertJsonPath('data.version', '1.9.0');

        AppRelease::query()->where('version', '1.9.0')->update(['is_hidden' => true]);
        $this->withToken($token)->getJson('/api/v1/app/kasir/latest')
            ->assertOk()
            ->assertJsonPath('data.version', '1.2.0')
            ->assertJsonPath('data.downloads.legacy', null);
    }

    #[DataProvider('staffRoles')]
    public function test_latest_api_is_open_to_every_staff_role(string $role): void
    {
        $this->withToken($this->user($role)->createToken('hp')->plainTextToken)
            ->getJson('/api/v1/app/kasir/latest')
            ->assertNotFound(); // lolos izin, hanya belum ada rilis
    }

    /** @return array<string, array{string}> */
    public static function staffRoles(): array
    {
        return ['owner' => ['owner'], 'admin' => ['admin'], 'kasir' => ['kasir'], 'gudang' => ['gudang']];
    }

    public function test_latest_api_rejects_guests_and_other_roles(): void
    {
        $this->getJson('/api/v1/app/kasir/latest')->assertUnauthorized();

        $this->withToken($this->user('pelanggan')->createToken('hp')->plainTextToken)
            ->getJson('/api/v1/app/kasir/latest')
            ->assertForbidden();
    }

    public function test_latest_api_rejects_inactive_staff(): void
    {
        $this->withToken($this->user('kasir', active: false)->createToken('hp')->plainTextToken)
            ->getJson('/api/v1/app/kasir/latest')
            ->assertForbidden();
    }

    // --- Tarik manual ---------------------------------------------------------------------------

    public function test_sync_command_pulls_releases_and_handles_rate_limit(): void
    {
        Http::fake([
            'api.github.com/repos/diazill/mir-kasir/releases*' => Http::sequence()
                ->push([
                    $this->payload('v1.1.0')['release'],
                    $this->payload('v1.0.0')['release'],
                    $this->payload('v1.2.0', draft: true)['release'],
                ])
                ->push(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Reset' => (string) now()->addMinutes(20)->timestamp]),
        ]);

        $this->artisan('app-releases:sync')
            ->expectsOutputToContain('2 rilis dicatat, 1 diabaikan')
            ->assertSuccessful();
        $this->assertSame(['1.0.0', '1.1.0'], AppRelease::query()->orderBy('version')->pluck('version')->all());

        $this->artisan('app-releases:sync')
            ->expectsOutputToContain('Batas akses GitHub tercapai')
            ->assertFailed();
        $this->assertSame(2, AppRelease::query()->count());

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.github.com/repos/diazill/mir-kasir/releases?per_page=30');
    }

    // --- Halaman dashboard ----------------------------------------------------------------------

    public function test_page_shows_latest_and_only_owner_can_fetch_and_hide(): void
    {
        $service = app(AppReleaseService::class);
        $service->upsert($this->payload('v1.1.0')['release'], AppReleaseService::SOURCE_SYNC);
        $old = $service->upsert($this->payload('v1.0.0')['release'], AppReleaseService::SOURCE_SYNC);
        AppRelease::query()->where('version', '1.1.0')->update(['notes' => "**Baru**\n<script>alert(1)</script>"]);

        $this->actingAs($this->user('admin'));
        $this->get('/admin/aplikasi-kasir')
            ->assertOk()
            ->assertSee('Versi terbaru: 1.1.0')
            ->assertSee('Unduh · 29,2 MB')
            ->assertSee('Unduh HP lama · 24,6 MB')
            ->assertSee('HP menolak memasang?')
            ->assertSee('data-qr="arm64"', false)
            ->assertSee('data-qr="legacy"', false)
            ->assertSee(QrCode::svg('https://github.com/diazill/mir-kasir/releases/download/v1.1.0/mir-kasir-1.1.0-arm64.apk', 200), false)
            ->assertSee('<strong>Baru</strong>', false)
            ->assertDontSee('<script>alert(1)</script>', false);

        Livewire::test(AppReleases::class)
            ->assertActionHidden('fetch')
            ->assertActionHidden('toggleHidden', ['release' => $old->id]);

        $this->actingAs($this->user('owner'));
        Livewire::test(AppReleases::class)
            ->assertActionVisible('fetch')
            ->callAction('toggleHidden', arguments: ['release' => $old->id]);
        $this->assertTrue($old->fresh()->is_hidden);
        $this->assertSame('updated', AuditLog::query()->where('subject_type', 'app_release')->latest('id')->value('action'));

        $this->actingAs($this->user('kasir'));
        $this->get('/admin/aplikasi-kasir')->assertForbidden();
    }

    public function test_page_shows_empty_state_and_fetch_error_without_crashing(): void
    {
        Http::fake(['api.github.com/*' => Http::response(['message' => 'rate limited'], 429)]);
        $this->actingAs($this->user('owner'));

        $this->get('/admin/aplikasi-kasir')->assertOk()->assertSee('Belum ada rilis.');

        Livewire::test(AppReleases::class)
            ->callAction('fetch')
            ->assertNotified('Gagal mengambil dari GitHub');
    }

    // --- Bantuan --------------------------------------------------------------------------------

    /** @return array<string, mixed> payload webhook `release` seperti dari GitHub */
    private function payload(
        string $tag,
        string $action = 'published',
        bool $draft = false,
        bool $prerelease = false,
        string $repo = 'diazill/mir-kasir',
        bool $legacy = true,
    ): array {
        $version = ltrim($tag, 'v');
        $base = "https://github.com/diazill/mir-kasir/releases/download/{$tag}/mir-kasir-{$version}";

        return [
            'action' => $action,
            'repository' => ['full_name' => $repo],
            'release' => [
                'tag_name' => $tag,
                'name' => "MIR Kasir {$version}",
                'draft' => $draft,
                'prerelease' => $prerelease,
                'body' => "**Mode Kasir**\n- Bayar tunai tersimpan",
                'published_at' => '2026-12-07T10:15:00Z',
                'html_url' => "https://github.com/diazill/mir-kasir/releases/tag/{$tag}",
                'assets' => array_values(array_filter([
                    ['name' => "mir-kasir-{$version}-arm64.apk", 'size' => 29200000, 'browser_download_url' => "{$base}-arm64.apk"],
                    $legacy ? ['name' => "mir-kasir-{$version}-hp-lama.apk", 'size' => 24600000, 'browser_download_url' => "{$base}-hp-lama.apk"] : null,
                    ['name' => 'SHA256SUMS.txt', 'size' => 200, 'browser_download_url' => 'https://github.com/diazill/mir-kasir/releases/download/x/SHA256SUMS.txt'],
                ])),
            ],
        ];
    }

    private function webhook(string $event, array $payload, ?string $secret = self::SECRET)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/v1/webhooks/github', [], [], [], $this->headers($event) + [
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, (string) $secret),
        ], $body);
    }

    /** @return array<string, string> */
    private function headers(string $event): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_GITHUB_EVENT' => $event];
    }

    private function user(string $role, bool $active = true): User
    {
        static $n = 0;
        $n++;

        return User::query()->create([
            'name' => ucfirst($role) . " {$n}", 'email' => "{$role}{$n}@example.test",
            'password' => 'password', 'role' => $role, 'is_active' => $active,
        ]);
    }
}
