<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CustomerAuth\LogWhatsAppSender;
use App\Services\CustomerAuth\UnconfiguredWhatsAppSender;
use App\Services\CustomerAuth\WhatsAppSender;
use App\Support\ClientIp;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Pengirim OTP WhatsApp. Tambahkan driver di sini setelah owner memilih layanan.
        $this->app->bind(WhatsAppSender::class, fn () => match (config('services.whatsapp.driver')) {
            'log' => new LogWhatsAppSender(),
            default => new UnconfiguredWhatsAppSender(),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Alias pendek untuk inventory_movements.reference_type (tidak di-enforce agar
        // morph lain seperti token Sanctum tetap memakai nama class).
        Relation::morphMap([
            'purchase' => Purchase::class,
            'transaction' => Transaction::class,
            'order' => \App\Models\Order::class,
        ]);

        // Dokumentasi API (/docs/api): hanya owner dan admin yang login di panel admin.
        Gate::define('viewApiDocs', fn (?User $user): bool => (bool) $user?->is_active && $user->hasRole('owner', 'admin'));

        // Katalog publik: 120/menit per IP. Server toko online (Next.js) yang mengirim header
        // X-Storefront-Key yang benar mendapat batas sendiri yang lebih longgar, supaya build
        // (prerender semua halaman produk) tidak kena 429. Kunci hanya disimpan di env kedua server.
        RateLimiter::for('public-api', function (Request $request): Limit {
            if (ClientIp::isStorefront($request)) {
                return Limit::perMinute((int) config('services.storefront.per_minute'))->by('storefront');
            }

            return Limit::perMinute(120)->by($request->ip());
        });

        // Akun toko online: dihitung per pengunjung (X-Client-IP dari server toko online, lihat ClientIp),
        // bukan per IP server Next.js, supaya salah ketik kata sandi satu orang tidak mengunci semua pelanggan.
        RateLimiter::for('customer-auth', function (Request $request): array {
            $ip = (string) ClientIp::of($request);
            $identifier = mb_strtolower(trim((string) ($request->input('email') ?: $request->input('phone'))));

            return array_filter([
                Limit::perMinute(30)->by("customer-auth-ip:{$ip}"),
                // 10, bukan 5: satu kali masuk dengan OTP bisa butuh minta kode + beberapa kali salah ketik.
                $identifier !== '' ? Limit::perMinute(10)->by('customer-auth-id:' . sha1($identifier) . "|{$ip}") : null,
            ]);
        });

        RateLimiter::for('customer-forgot', function (Request $request): array {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('customer-forgot-ip:' . ClientIp::of($request)),
                Limit::perHour(5)->by('customer-forgot-email:' . sha1($email)),
            ];
        });

        // Buat pesanan / unggah bukti bayar: 10 per menit per akun.
        RateLimiter::for('customer-order', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('customer-order:' . ($request->user()?->getAuthIdentifier() ?? ClientIp::of($request))));

        RateLimiter::for('customer-api', fn (Request $request): Limit => Limit::perMinute(120)
            ->by('customer-api:' . ($request->user()?->getAuthIdentifier() ?? ClientIp::of($request))));

        // Semua endpoint memakai Bearer token kecuali yang ditandai @unauthenticated.
        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi): void {
            $openApi->secure(SecurityScheme::http('bearer'));
        });
    }
}
