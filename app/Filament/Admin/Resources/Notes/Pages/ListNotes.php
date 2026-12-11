<?php

namespace App\Filament\Admin\Resources\Notes\Pages;

use App\Filament\Admin\Resources\Notes\NoteResource;
use Filament\Actions;
use App\Filament\Admin\Resources\Pages\ListRecords;

class ListNotes extends ListRecords
{
    protected static string $resource = NoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('New note'),
        ];
    }
}
