<?php

namespace App\Filament\Admin\Resources\Users\Pages;

use App\Filament\Admin\Resources\Users\Concerns\HandlesUserListDoubleClickCellEdit;
use App\Filament\Admin\Resources\Users\UserResource;
use Filament\Actions;
use App\Filament\Admin\Resources\Pages\ListRecords;

class ListUsers extends ListRecords
{
    use HandlesUserListDoubleClickCellEdit;

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
