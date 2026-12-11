<?php

namespace App\Filament\Admin\Resources\Customers\Pages;

use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Users\Concerns\HandlesUserListDoubleClickCellEdit;
use Filament\Actions;
use App\Filament\Admin\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    use HandlesUserListDoubleClickCellEdit;

    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
