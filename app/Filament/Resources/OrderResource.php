<?php

namespace App\Filament\Resources;

use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessException;
use App\Filament\Resources\OrderResource\Pages;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Services\OrderService;
use App\Support\Money;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Pesanan toko online. Dibuat pembeli dari toko online; di sini staf memverifikasi pembayaran, memproses,
 * mengirim, dan menyelesaikan atau membatalkan. Tidak ada tambah/ubah/hapus langsung.
 */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';
    protected static ?string $navigationGroup = 'Penjualan';
    protected static ?string $modelLabel = 'Pesanan online';
    protected static ?string $pluralModelLabel = 'Pesanan online';
    protected static ?string $slug = 'pesanan-online';
    protected static ?string $recordTitleAttribute = 'order_no';
    protected static ?int $navigationSort = -1;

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

    /** Jumlah pesanan yang menunggu tindakan staf. */
    public static function getNavigationBadge(): ?string
    {
        $count = Order::query()->whereIn('status', OrderStatus::needsStaffAction())->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Menunggu verifikasi, konfirmasi, atau diproses';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('items'))
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('order_no')->label('No. pesanan')->searchable(),
                Tables\Columns\TextColumn::make('created_at')->label('Waktu')->dateTime('d M Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('customer_name')
                    ->label('Pembeli')
                    ->description(fn (Order $record): string => $record->customer_phone)
                    ->searchable(['customer_name', 'customer_phone']),
                Tables\Columns\TextColumn::make('items_count')->label('Item'),
                Tables\Columns\TextColumn::make('total')->label('Total')->formatStateUsing(fn ($state): string => Money::rupiah($state))->sortable(),
                Tables\Columns\TextColumn::make('payment_method')
                    ->label('Bayar')
                    ->formatStateUsing(fn (OrderPaymentMethod $state): string => $state->label())
                    ->description(fn (Order $record): ?string => $record->paid_at ? 'Lunas' : null),
                Tables\Columns\TextColumn::make('delivery_method')
                    ->label('Terima')
                    ->formatStateUsing(fn (string $state): string => Order::DELIVERY_METHODS[$state] ?? $state)
                    ->description(fn (Order $record): ?string => $record->delivery_area_name),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                    ->color(fn (OrderStatus $state): string => $state->color()),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('payment_method')->label('Bayar')->options(OrderPaymentMethod::options()),
                Tables\Filters\SelectFilter::make('delivery_method')->label('Terima')->options(Order::DELIVERY_METHODS),
                Tables\Filters\Filter::make('created_at')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Dari'),
                        Forms\Components\DatePicker::make('until')->label('Sampai'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make()->columns(4)->schema([
                Infolists\Components\TextEntry::make('order_no')->label('No. pesanan'),
                Infolists\Components\TextEntry::make('created_at')->label('Waktu pesan')->dateTime('d M Y H:i'),
                Infolists\Components\TextEntry::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (OrderStatus $state): string => $state->label())
                    ->color(fn (OrderStatus $state): string => $state->color()),
                Infolists\Components\TextEntry::make('total')->label('Total')->formatStateUsing(fn ($state): string => Money::rupiah($state))->weight('bold'),
            ]),

            Infolists\Components\Grid::make(3)->schema([
                Infolists\Components\Section::make('Pembeli')->columnSpan(1)->schema([
                    Infolists\Components\TextEntry::make('customer_name')->label('Nama'),
                    Infolists\Components\TextEntry::make('customer_phone')
                        ->label('HP / WhatsApp')
                        ->url(fn (Order $record): string => 'https://wa.me/' . $record->customer_phone, shouldOpenInNewTab: true)
                        ->color('primary'),
                    Infolists\Components\TextEntry::make('customer_email')->label('Email')->placeholder('-'),
                    Infolists\Components\TextEntry::make('customer.name')
                        ->label('Pelanggan toko')
                        ->placeholder('Belum tertaut (ditautkan saat pesanan diproses)')
                        ->url(fn (Order $record): ?string => $record->customer && ! $record->customer->trashed()
                            ? CustomerResource::getUrl('edit', ['record' => $record->customer_id])
                            : null),
                ]),

                Infolists\Components\Section::make('Pengiriman')->columnSpan(1)->schema([
                    Infolists\Components\TextEntry::make('delivery_method')
                        ->label('Cara terima')
                        ->formatStateUsing(fn (string $state, Order $record): string => (Order::DELIVERY_METHODS[$state] ?? $state)
                            . ($record->delivery_area_name ? " · {$record->delivery_area_name}" : '')),
                    Infolists\Components\TextEntry::make('recipient_name')
                        ->label('Penerima')
                        ->state(fn (Order $record): ?string => $record->isDelivery() ? "{$record->recipient_name} ({$record->recipient_phone})" : null)
                        ->visible(fn (Order $record): bool => $record->isDelivery()),
                    Infolists\Components\TextEntry::make('address_line')
                        ->label('Alamat')
                        ->state(fn (Order $record): ?string => $record->addressText())
                        ->helperText(fn (Order $record): ?string => $record->address_notes)
                        ->url(fn (Order $record): ?string => $record->latitude !== null && $record->longitude !== null
                            ? "https://www.google.com/maps?q={$record->latitude},{$record->longitude}"
                            : null, shouldOpenInNewTab: true)
                        ->visible(fn (Order $record): bool => $record->isDelivery()),
                    Infolists\Components\TextEntry::make('shipping_note')->label('Catatan antar / resi')->placeholder('-'),
                ]),

                Infolists\Components\Section::make('Pembayaran')->columnSpan(1)->schema([
                    Infolists\Components\TextEntry::make('payment_method')
                        ->label('Cara bayar')
                        ->formatStateUsing(fn (OrderPaymentMethod $state): string => $state->label()),
                    Infolists\Components\TextEntry::make('payment_state')
                        ->label('Status bayar')
                        ->badge()
                        ->state(fn (Order $record): string => match (true) {
                            $record->paid_at !== null => 'Lunas ' . $record->paid_at->format('d M Y H:i'),
                            $record->status === OrderStatus::Cancelled => 'Tidak dibayar',
                            ! $record->payment_method->needsProof() => 'Dibayar saat terima barang',
                            $record->hasPaymentProof() => 'Bukti masuk, perlu diperiksa',
                            default => 'Belum bayar · batas ' . $record->payment_due_at?->format('d M H:i'),
                        })
                        ->color(fn (Order $record): string => match (true) {
                            $record->paid_at !== null => 'success',
                            $record->hasPaymentProof() && $record->status === OrderStatus::AwaitingVerification => 'warning',
                            default => 'gray',
                        }),
                    Infolists\Components\TextEntry::make('verifier.name')->label('Diverifikasi oleh')->visible(fn (Order $record): bool => $record->payment_verified_by !== null),
                    Infolists\Components\TextEntry::make('payment_rejection_reason')->label('Alasan bukti ditolak')->visible(fn (Order $record): bool => filled($record->payment_rejection_reason)),
                    Infolists\Components\TextEntry::make('payment_proof')
                        ->label('Bukti bayar')
                        ->state(fn (Order $record): string => 'Buka bukti bayar (' . $record->payment_proof_uploaded_at?->format('d M H:i') . ')')
                        ->url(fn (Order $record): string => route('filament.admin.orders.proof', $record), shouldOpenInNewTab: true)
                        ->color('primary')
                        ->visible(fn (Order $record): bool => $record->hasPaymentProof()),
                    Infolists\Components\ImageEntry::make('payment_proof_preview')
                        ->hiddenLabel()
                        ->state(fn (Order $record): string => route('filament.admin.orders.proof', $record))
                        ->height(240)
                        ->extraImgAttributes(['style' => 'object-fit: contain; max-width: 100%;'])
                        ->visible(fn (Order $record): bool => $record->hasPaymentProof() && ! str_ends_with(strtolower((string) $record->payment_proof_path), '.pdf')),
                ]),
            ]),

            Infolists\Components\Section::make('Barang')->schema([
                Infolists\Components\RepeatableEntry::make('items')
                    ->hiddenLabel()
                    ->columns(5)
                    ->schema([
                        Infolists\Components\TextEntry::make('title')->label('Produk')->columnSpan(2),
                        Infolists\Components\TextEntry::make('qty')
                            ->label('Jumlah')
                            ->formatStateUsing(fn ($state, $record): string => Product::formatQty($state) . ' ' . $record->unit_name),
                        Infolists\Components\TextEntry::make('price')->label('Harga')->formatStateUsing(fn ($state): string => Money::rupiah($state)),
                        Infolists\Components\TextEntry::make('subtotal')->label('Subtotal')->formatStateUsing(fn ($state): string => Money::rupiah($state)),
                    ]),
                Infolists\Components\Grid::make(3)->schema([
                    Infolists\Components\TextEntry::make('subtotal')->label('Subtotal barang')->formatStateUsing(fn ($state): string => Money::rupiah($state)),
                    Infolists\Components\TextEntry::make('delivery_fee')->label('Ongkir')->formatStateUsing(fn ($state): string => Money::rupiah($state)),
                    Infolists\Components\TextEntry::make('total')->label('Total')->formatStateUsing(fn ($state): string => Money::rupiah($state))->weight('bold'),
                ]),
            ]),

            Infolists\Components\Section::make('Catatan')->columns(2)->schema([
                Infolists\Components\TextEntry::make('customer_notes')->label('Dari pembeli')->placeholder('-'),
                Infolists\Components\TextEntry::make('internal_notes')->label('Internal (tidak terlihat pembeli)')->placeholder('-'),
                Infolists\Components\TextEntry::make('cancel_reason')
                    ->label('Alasan batal')
                    ->columnSpanFull()
                    ->visible(fn (Order $record): bool => $record->status === OrderStatus::Cancelled),
            ]),

            Infolists\Components\Section::make('Riwayat status')->collapsible()->schema([
                Infolists\Components\RepeatableEntry::make('histories')
                    ->hiddenLabel()
                    ->columns(4)
                    ->schema([
                        Infolists\Components\TextEntry::make('created_at')->label('Waktu')->dateTime('d M Y H:i'),
                        Infolists\Components\TextEntry::make('to_status')
                            ->label('Status')
                            ->badge()
                            ->formatStateUsing(fn (OrderStatusHistory $record): string => $record->toLabel())
                            ->color(fn (string $state): string => OrderStatus::tryFrom($state)?->color() ?? 'gray'),
                        Infolists\Components\TextEntry::make('actor_name')
                            ->label('Oleh')
                            ->state(fn (OrderStatusHistory $record): string => match ($record->actor) {
                                OrderStatusHistory::ACTOR_CUSTOMER => 'Pembeli (' . $record->actor_name . ')',
                                OrderStatusHistory::ACTOR_SYSTEM => 'Sistem',
                                default => (string) $record->actor_name,
                            }),
                        Infolists\Components\TextEntry::make('note')->label('Catatan')->placeholder('-'),
                    ]),
            ]),
        ]);
    }

    /**
     * Aksi di halaman detail pesanan. Error aturan bisnis (mis. STOK_TIDAK_CUKUP saat diproses) tampil sebagai notifikasi.
     *
     * @return array<int, \Filament\Actions\Action>
     */
    public static function detailActions(): array
    {
        $service = fn (): OrderService => app(OrderService::class);

        return [
            static::action('verifyPayment', 'Terima pembayaran', 'heroicon-o-check-circle', 'success')
                ->visible(fn (Order $record): bool => $record->payment_method->needsProof()
                    && in_array($record->status, [OrderStatus::AwaitingPayment, OrderStatus::AwaitingVerification], true))
                ->modalDescription(fn (Order $record): string => 'Pastikan uang ' . Money::rupiah($record->total) . ' sudah masuk. Stok barang akan dikurangi dan pesanan masuk Diproses.')
                ->form([Forms\Components\TextInput::make('note')->label('Catatan (opsional)')->maxLength(300)])
                ->action(static::run(fn (Order $record, array $data) => $service()->verifyPayment($record, auth()->user(), $data['note'] ?? null), 'Pembayaran diterima. Pesanan diproses.')),

            static::action('rejectPayment', 'Tolak bukti bayar', 'heroicon-o-x-mark', 'danger')
                ->visible(fn (Order $record): bool => $record->status === OrderStatus::AwaitingVerification)
                ->modalDescription('Pesanan kembali menunggu pembayaran dengan batas waktu baru, dan pembeli diminta mengunggah ulang.')
                ->form([Forms\Components\Textarea::make('reason')->label('Alasan (terlihat pembeli)')->required()->maxLength(300)])
                ->action(static::run(fn (Order $record, array $data) => $service()->rejectPayment($record, auth()->user(), $data['reason']), 'Bukti bayar ditolak.')),

            static::action('confirm', 'Konfirmasi pesanan', 'heroicon-o-check-circle', 'success')
                ->visible(fn (Order $record): bool => $record->status === OrderStatus::AwaitingConfirmation)
                ->modalDescription('Pesanan bayar di tempat diterima. Stok barang akan dikurangi dan pesanan masuk Diproses.')
                ->action(static::run(fn (Order $record) => $service()->confirm($record, auth()->user()), 'Pesanan dikonfirmasi dan diproses.')),

            static::action('ship', 'Tandai dikirim', 'heroicon-o-truck', 'primary')
                ->visible(fn (Order $record): bool => $record->status === OrderStatus::Processing && $record->isDelivery())
                ->form([Forms\Components\TextInput::make('note')->label('Kurir / nomor resi / catatan (terlihat pembeli)')->maxLength(300)])
                ->action(static::run(fn (Order $record, array $data) => $service()->ship($record, auth()->user(), $data['note'] ?? null), 'Pesanan ditandai dikirim.')),

            static::action('readyForPickup', 'Siap diambil', 'heroicon-o-building-storefront', 'primary')
                ->visible(fn (Order $record): bool => $record->status === OrderStatus::Processing && ! $record->isDelivery())
                ->form([Forms\Components\TextInput::make('note')->label('Catatan (terlihat pembeli)')->maxLength(300)])
                ->action(static::run(fn (Order $record, array $data) => $service()->readyForPickup($record, auth()->user(), $data['note'] ?? null), 'Pesanan ditandai siap diambil.')),

            static::action('complete', 'Selesai', 'heroicon-o-check-badge', 'success')
                ->visible(fn (Order $record): bool => in_array($record->status, [OrderStatus::Shipped, OrderStatus::ReadyForPickup], true))
                ->modalDescription(fn (Order $record): string => $record->paid_at === null
                    ? 'Barang sudah diterima dan dibayar ' . Money::rupiah($record->total) . ' (bayar di tempat).'
                    : 'Barang sudah diterima pembeli.')
                ->action(static::run(fn (Order $record) => $service()->complete($record, auth()->user()), 'Pesanan selesai.')),

            static::action('cancel', 'Batalkan', 'heroicon-o-x-circle', 'danger')
                ->visible(fn (Order $record): bool => $record->status->isOpen())
                ->modalDescription(fn (Order $record): string => $record->stock_deducted_at !== null
                    ? 'Stok barang pesanan ini akan dikembalikan. Bila pembeli sudah membayar, kembalikan uangnya secara manual.'
                    : 'Pembeli akan melihat alasan pembatalan.')
                ->form([Forms\Components\Textarea::make('reason')->label('Alasan (terlihat pembeli)')->required()->maxLength(300)])
                ->action(static::run(fn (Order $record, array $data) => $service()->cancelByStaff($record, auth()->user(), $data['reason']), 'Pesanan dibatalkan.')),

            \Filament\Actions\Action::make('internalNotes')
                ->label('Catatan internal')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->fillForm(fn (Order $record): array => ['internal_notes' => $record->internal_notes])
                ->form([Forms\Components\Textarea::make('internal_notes')->label('Catatan internal (tidak terlihat pembeli)')->rows(4)->maxLength(2000)])
                ->action(function (Order $record, array $data) use ($service): void {
                    $service()->updateInternalNotes($record, $data['internal_notes'] ?? null);
                    Notification::make()->success()->title('Catatan disimpan.')->send();
                }),

            \Filament\Actions\Action::make('invoice')
                ->label('Cetak faktur')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn (Order $record): string => route('filament.admin.orders.invoice', $record), shouldOpenInNewTab: true),
        ];
    }

    private static function action(string $name, string $label, string $icon, string $color): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->modalHeading(fn (Order $record): string => "{$label}: {$record->order_no}")
            ->modalSubmitActionLabel($label);
    }

    private static function run(\Closure $callback, string $success): \Closure
    {
        return function (Order $record, array $data, \Filament\Actions\Action $action) use ($callback, $success): void {
            try {
                $callback($record, $data);
            } catch (BusinessException $exception) {
                Notification::make()->danger()->title('Gagal')->body($exception->getMessage())->persistent()->send();
                $action->halt();
            }

            Notification::make()->success()->title($success)->send();
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'view' => Pages\ViewOrder::route('/{record}'),
        ];
    }
}
