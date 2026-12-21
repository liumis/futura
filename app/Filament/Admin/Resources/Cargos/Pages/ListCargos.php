<?php

namespace App\Filament\Admin\Resources\Cargos\Pages;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Concerns\HandlesCargoListDoubleClickCellEdit;
use App\Filament\Admin\Resources\Pages\ListRecords;
use Filament\Actions;

class ListCargos extends ListRecords
{
    use HandlesCargoListDoubleClickCellEdit;

    protected static string $resource = CargoResource::class;

    public function mount(): void
    {
        parent::mount();

        $url = CargoResource::autoOrderUrlWhenNeeded();
        if ($url !== null) {
            $this->redirect($url);
        }
    }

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
