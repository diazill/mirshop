<?php

namespace App\Filament\Resources\DeliveryAreaResource\Pages;

use App\Filament\Resources\DeliveryAreaResource;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;

class ManageDeliveryAreas extends ManageRecords
{
    protected static string $resource = DeliveryAreaResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()->label('Tambah area')];
    }
}
