<?php

namespace App\Filament\Admin\Resources\Contacts\Pages;

use App\Filament\Admin\Resources\Contacts\Concerns\HandlesContactListDoubleClickCellEdit;
use App\Filament\Admin\Resources\Contacts\ContactResource;
use Filament\Actions;
use App\Filament\Admin\Resources\Pages\ListRecords;

class ListContacts extends ListRecords
{
    use HandlesContactListDoubleClickCellEdit;

    protected static string $resource = ContactResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
