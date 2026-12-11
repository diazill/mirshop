<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Filament\Resources\OrderResource;
use Filament\Resources\Pages\ViewRecord;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        // Muat ulang setelah aksi supaya status, tombol, dan riwayat sesuai keadaan terbaru.
        return array_map(
            fn ($action) => $action->after(fn () => $this->redirect(OrderResource::getUrl('view', ['record' => $this->record]))),
            OrderResource::detailActions(),
        );
    }
}
