<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    public function getTabs(): array
    {
        $tabs = [
            'perlu_tindakan' => Tab::make('Perlu tindakan')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', OrderStatus::needsStaffAction()))
                ->badge(fn (): ?int => Order::query()->whereIn('status', OrderStatus::needsStaffAction())->count() ?: null)
                ->badgeColor('warning'),
            'semua' => Tab::make('Semua'),
        ];

        foreach (OrderStatus::cases() as $status) {
            $tabs[$status->value] = Tab::make($status->label())
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', $status));
        }

        return $tabs;
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return Order::query()->whereIn('status', OrderStatus::needsStaffAction())->exists() ? 'perlu_tindakan' : 'semua';
    }
}
