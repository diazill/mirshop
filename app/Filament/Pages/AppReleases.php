<?php

namespace App\Filament\Pages;

use App\Exceptions\AppReleaseSyncException;
use App\Models\AppRelease;
use App\Services\AppReleaseService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * Daftar rilis aplikasi HP MIR Kasir dan link unduhnya (aset GitHub Releases). Owner dan admin melihat dan mengunduh;
 * hanya owner yang bisa "Ambil dari GitHub" dan menyembunyikan rilis bermasalah (tidak muncul di API aplikasi).
 */
class AppReleases extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-device-phone-mobile';
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?string $navigationLabel = 'Aplikasi Kasir';
    protected static ?string $title = 'Aplikasi Kasir';
    protected static ?string $slug = 'aplikasi-kasir';
    protected static string $view = 'filament.pages.app-releases';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasRole('owner', 'admin');
    }

    private static function isOwner(): bool
    {
        return (bool) auth()->user()?->hasRole('owner');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fetch')
                ->label('Ambil dari GitHub')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn (): bool => self::isOwner())
                ->action(function (AppReleaseService $releases): void {
                    abort_unless(self::isOwner(), 403);

                    try {
                        $result = $releases->syncFromGitHub();
                    } catch (AppReleaseSyncException $e) {
                        Notification::make()->danger()->title('Gagal mengambil dari GitHub')->body($e->getMessage())->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title("{$result['saved']} rilis dicatat dari GitHub.")
                        ->body($result['ignored'] > 0 ? "{$result['ignored']} diabaikan (draft, prerelease, atau tag bukan vX.Y.Z)." : null)
                        ->send();
                }),
        ];
    }

    public function toggleHiddenAction(): Action
    {
        return Action::make('toggleHidden')
            ->label(fn (array $arguments): string => $this->findRelease($arguments)?->is_hidden ? 'Tampilkan' : 'Sembunyikan')
            ->icon(fn (array $arguments): string => $this->findRelease($arguments)?->is_hidden ? 'heroicon-m-eye' : 'heroicon-m-eye-slash')
            ->color('gray')
            ->size('sm')
            ->link()
            ->visible(fn (): bool => self::isOwner())
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => ($this->findRelease($arguments)?->is_hidden ? 'Tampilkan' : 'Sembunyikan') . ' versi ' . $this->findRelease($arguments)?->version . '?')
            ->modalDescription(fn (array $arguments): string => $this->findRelease($arguments)?->is_hidden
                ? 'Versi ini akan kembali ditawarkan ke aplikasi bila merupakan versi tertinggi.'
                : 'Aplikasi tidak akan menawarkan versi ini lagi. Versi tertinggi berikutnya yang tidak disembunyikan menjadi versi terbaru.')
            ->action(function (array $arguments): void {
                abort_unless(self::isOwner(), 403);
                $release = $this->findRelease($arguments) ?? abort(404);
                $release->update(['is_hidden' => ! $release->is_hidden]);

                Notification::make()->success()->title($release->is_hidden ? "Versi {$release->version} disembunyikan." : "Versi {$release->version} ditampilkan.")->send();
            });
    }

    /** @param  array<string, mixed>  $arguments */
    private function findRelease(array $arguments): ?AppRelease
    {
        return AppRelease::query()->where('app', AppRelease::APP_KASIR)->find($arguments['release'] ?? null);
    }

    protected function getViewData(): array
    {
        $latest = AppRelease::latestVisible(AppRelease::APP_KASIR);

        /** @var Collection<int, AppRelease> $others */
        $others = AppRelease::query()
            ->where('app', AppRelease::APP_KASIR)
            ->when($latest, fn ($q) => $q->whereKeyNot($latest->id))
            ->newestFirst()
            ->get();

        return ['latest' => $latest, 'others' => $others, 'isOwner' => self::isOwner()];
    }
}
