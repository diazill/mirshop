<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DeliveryAreaResource\Pages;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Support\Money;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Area antar pesanan online dan ongkirnya. Hanya owner. Area yang sudah dipakai pesanan cukup dinonaktifkan. */
class DeliveryAreaResource extends Resource
{
    protected static ?string $model = DeliveryArea::class;

    protected static ?string $navigationIcon = 'heroicon-o-map';
    protected static ?string $navigationGroup = 'Pengaturan';
    protected static ?string $modelLabel = 'Area antar';
    protected static ?string $pluralModelLabel = 'Area antar';
    protected static ?string $slug = 'area-antar';
    protected static ?int $navigationSort = 0;

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->hasRole('owner');
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return static::canViewAny() && ! Order::query()->where('delivery_area_id', $record->getKey())->exists();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')
                ->label('Nama area')
                ->required()
                ->maxLength(100)
                ->helperText('Yang dipilih pembeli saat checkout, mis. "Kecamatan Sumberjaya" atau "Radius 0–5 km".'),
            Forms\Components\TextInput::make('fee')
                ->label('Ongkir')
                ->required()
                ->numeric()
                ->minValue(0)
                ->maxValue(10_000_000)
                ->prefix('Rp')
                ->helperText('Isi 0 untuk gratis ongkir.'),
            Forms\Components\TextInput::make('description')
                ->label('Keterangan (opsional)')
                ->maxLength(300)
                ->placeholder('Desa yang termasuk, estimasi waktu antar, …')
                ->columnSpanFull(),
            Forms\Components\TextInput::make('sort_order')->label('Urutan')->numeric()->minValue(0)->maxValue(999)->default(0),
            Forms\Components\Toggle::make('is_active')->label('Aktif')->default(true)->inline(false),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Area')->description(fn (DeliveryArea $record): ?string => $record->description)->searchable(),
                Tables\Columns\TextColumn::make('fee')->label('Ongkir')->formatStateUsing(fn ($state): string => (int) $state === 0 ? 'Gratis' : Money::rupiah($state)),
                Tables\Columns\IconColumn::make('is_active')->label('Aktif')->boolean(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->emptyStateHeading('Belum ada area antar')
            ->emptyStateDescription('Tambahkan minimal satu area agar pembeli bisa memilih "Diantar" saat checkout.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageDeliveryAreas::route('/'),
        ];
    }
}
