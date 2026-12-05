<?php

namespace App\Filament\Resources\CustomerAccountResource\Pages;

use App\Filament\Resources\CustomerAccountResource;
use Filament\Resources\Pages\ManageRecords;

class ManageCustomerAccounts extends ManageRecords
{
    protected static string $resource = CustomerAccountResource::class;
}
