<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CustomerAccountResource\Pages;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Services\CustomerAuth\CustomerAccountService;
use App\Support\AuditLogger;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Password;

/**
 * Akun pelanggan toko online. Admin tidak membuat atau melihat kata sandi; yang bisa dilakukan:
 * menautkan ke Pelanggan toko, menonaktifkan, dan mengirim tautan reset kata sandi. Semua tercatat di audit log.
 */
class CustomerAccountResource extends Resource
{
    protected static ?string $model = CustomerAccount::class;

    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $modelLabel = 'Akun toko online';
    protected static ?string $pluralModelLabel = 'Akun toko online';
    protected static ?string $slug = 'akun-toko-online';
    protected static ?string $recordTitleAttribute = 'name';
    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->placeholder('-')
                    ->icon(fn (CustomerAccount $record): ?string => $record->email === null ? null
                        : ($record->email_verified_at ? 'heroicon-m-check-badge' : 'heroicon-m-exclamation-circle'))
                    ->iconColor(fn (CustomerAccount $record): string => $record->email_verified_at ? 'success' : 'warning')
                    ->tooltip(fn (CustomerAccount $record): ?string => $record->email === null ? null
                        : ($record->email_verified_at ? 'Terverifikasi' : 'Belum diverifikasi')),
                Tables\Columns\TextColumn::make('phone')
                    ->label('Nomor HP')
                    ->searchable()
                    ->placeholder('-')
                    ->icon(fn (CustomerAccount $record): ?string => $record->phone_verified_at ? 'heroicon-m-check-badge' : null)
                    ->iconColor('success'),
                Tables\Columns\TextColumn::make('login_methods')
                    ->label('Cara masuk')
                    ->badge()
                    ->state(fn (CustomerAccount $record): array => array_values(array_filter([
                        $record->hasPassword() && $record->email ? 'Email + sandi' : null,
                        $record->google_id ? 'Google' : null,
                        $record->phone_verified_at ? 'OTP WhatsApp' : null,
                    ]))),
                Tables\Columns\TextColumn::make('customer.name')
                    ->label('Pelanggan toko')
                    ->placeholder('Belum ditautkan')
                    ->url(fn (CustomerAccount $record): ?string => $record->customer_id
                        ? CustomerResource::getUrl('edit', ['record' => $record->customer_id])
                        : null),
                Tables\Columns\IconColumn::make('is_active')->label('Aktif')->boolean(),
                Tables\Columns\TextColumn::make('last_login_at')->label('Terakhir masuk')->since()->placeholder('-')->sortable(),
                Tables\Columns\TextColumn::make('created_at')->label('Daftar')->dateTime('d M Y')->sortable(),
                Tables\Columns\TextColumn::make('deleted_at')->label('Dihapus')->dateTime('d M Y')->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_active')->label('Aktif'),
                Tables\Filters\TernaryFilter::make('customer_id')
                    ->label('Tertaut ke Pelanggan toko')
                    ->nullable(),
                Tables\Filters\TrashedFilter::make()->label('Dihapus pelanggan'),
            ])
            ->actions([
                Tables\Actions\Action::make('link')
                    ->label(fn (CustomerAccount $record): string => $record->customer_id ? 'Ubah tautan' : 'Tautkan')
                    ->icon('heroicon-o-link')
                    ->visible(fn (CustomerAccount $record): bool => ! $record->trashed())
                    ->modalHeading('Tautkan ke Pelanggan toko')
                    ->modalDescription('Akun yang tertaut ditandai sebagai member. Harga langganan dan batas bon belum dipakai toko online.')
                    ->fillForm(fn (CustomerAccount $record): array => ['customer_id' => $record->customer_id])
                    ->form([
                        Forms\Components\Select::make('customer_id')
                            ->label('Pelanggan toko')
                            ->placeholder('Tidak ditautkan')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Customer::query()
                                ->where(function (Builder $q) use ($search): void {
                                    $q->whereRaw('LOWER(name) LIKE ?', ['%' . mb_strtolower(trim($search)) . '%']);

                                    if ($phone = Customer::normalizePhone($search)) {
                                        $q->orWhere('phone', 'like', "%{$phone}%");
                                    }
                                })
                                ->orderBy('name')
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(fn (Customer $c): array => [$c->id => trim("{$c->name} " . ($c->phone ? "({$c->phone})" : ''))])
                                ->all())
                            ->getOptionLabelUsing(fn ($value): ?string => Customer::withTrashed()->find($value)?->name)
                            ->helperText('Kosongkan untuk melepas tautan.'),
                    ])
                    ->action(function (CustomerAccount $record, array $data): void {
                        // customer_id sengaja tidak fillable: hanya admin yang boleh mengisinya, lewat aksi ini.
                        $record->forceFill(['customer_id' => $data['customer_id'] ?: null])->save();
                        Notification::make()->success()->title($record->customer_id ? 'Akun ditautkan.' : 'Tautan dilepas.')->send();
                    }),
                Tables\Actions\Action::make('toggleActive')
                    ->label(fn (CustomerAccount $record): string => $record->is_active ? 'Nonaktifkan' : 'Aktifkan')
                    ->icon(fn (CustomerAccount $record): string => $record->is_active ? 'heroicon-o-no-symbol' : 'heroicon-o-check-circle')
                    ->color(fn (CustomerAccount $record): string => $record->is_active ? 'warning' : 'success')
                    ->visible(fn (CustomerAccount $record): bool => ! $record->trashed())
                    ->requiresConfirmation()
                    ->modalDescription(fn (CustomerAccount $record): string => $record->is_active
                        ? 'Pelanggan langsung keluar dari semua perangkat dan tidak bisa masuk sampai diaktifkan lagi.'
                        : 'Pelanggan bisa masuk lagi.')
                    ->action(function (CustomerAccount $record): void {
                        app(CustomerAccountService::class)->setActive($record, ! $record->is_active);
                        Notification::make()->success()->title($record->is_active ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.')->send();
                    }),
                Tables\Actions\Action::make('sendReset')
                    ->label('Kirim reset sandi')
                    ->icon('heroicon-o-envelope')
                    ->color('gray')
                    ->visible(fn (CustomerAccount $record): bool => ! $record->trashed() && $record->email !== null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (CustomerAccount $record): string => "Tautan untuk membuat kata sandi baru dikirim ke {$record->email}. Admin tidak melihat kata sandinya.")
                    ->action(function (CustomerAccount $record): void {
                        $status = Password::broker('customer_accounts')->sendResetLink(['email' => $record->email]);

                        if ($status !== Password::RESET_LINK_SENT) {
                            Notification::make()->warning()->title('Tautan belum terkirim')
                                ->body('Tautan reset baru saja dikirim. Tunggu sebentar lalu coba lagi.')->send();

                            return;
                        }

                        AuditLogger::record(
                            action: 'password_reset_sent',
                            subjectType: 'customer_account',
                            subjectId: $record->id,
                            subjectLabel: $record->auditLabel(),
                        );

                        Notification::make()->success()->title("Tautan reset dikirim ke {$record->email}.")->send();
                    }),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('customer')
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageCustomerAccounts::route('/'),
        ];
    }
}
