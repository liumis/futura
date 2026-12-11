<?php

namespace App\Filament\Admin\Resources\Cargos\Pages;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Concerns\HandlesCargoListDoubleClickCellEdit;
use Filament\Actions;
use App\Filament\Admin\Resources\Pages\ListRecords;

class ListCargos extends ListRecords
{
    use HandlesCargoListDoubleClickCellEdit;

    protected static string $resource = CargoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
            Actions\Action::make('quickOrder')
                ->label('Quick order')
                ->icon('heroicon-o-bolt')
                ->color('primary')
                ->url(fn (): string => CargoResource::getUrl('create').'?'.http_build_query([
                    'quick_order' => 1,
                ])),
            Actions\Action::make('autoOrder')
                ->label('Auto order')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->url(fn (): string => CargoResource::getUrl('create').'?'.http_build_query([
                    'auto_order' => 1,
                ])),
        ];
    }
}
