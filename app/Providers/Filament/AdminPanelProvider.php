<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Pages;
use Illuminate\Support\Facades\Gate;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(\App\Filament\Pages\Auth\Login::class)
            ->colors([
                'primary' => Color::Amber,
            ])
            // Lonceng notifikasi: pesanan online baru dan bukti bayar masuk (dicek tiap 30 detik).
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            // Faktur cetak dan bukti bayar pesanan online (butuh login panel).
            ->authenticatedRoutes(function (): void {
                \Illuminate\Support\Facades\Route::get('/cetak/pesanan/{order}/faktur', [\App\Http\Controllers\OrderDocumentController::class, 'invoice'])
                    ->name('orders.invoice');
                \Illuminate\Support\Facades\Route::get('/cetak/pesanan/{order}/bukti-bayar', [\App\Http\Controllers\OrderDocumentController::class, 'proof'])
                    ->name('orders.proof');
            })
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->navigationItems([
                // Dokumentasi API dari Scramble (/docs/api), dibatasi gate viewApiDocs.
                NavigationItem::make('Dokumentasi API')
                    ->url('/docs/api', shouldOpenInNewTab: true)
                    ->icon('heroicon-o-book-open')
                    ->group('Pengaturan')
                    ->sort(100)
                    ->visible(fn (): bool => Gate::allows('viewApiDocs')),
            ])
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
                Widgets\FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
