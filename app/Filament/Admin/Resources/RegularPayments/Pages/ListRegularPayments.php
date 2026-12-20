<?php

namespace App\Filament\Admin\Resources\RegularPayments\Pages;

use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Filament\Admin\Resources\RegularPayments\RegularPaymentResource;
use Filament\Actions;

class ListRegularPayments extends ListRecords
{
    protected static string $resource = RegularPaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
