<?php

namespace App\Filament\Admin\Resources\Cargos\Pages;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Concerns\HandlesCargoListDoubleClickCellEdit;
use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Models\Supplier;
use Filament\Actions;

class ListCargos extends ListRecords
{
    use HandlesCargoListDoubleClickCellEdit;

    protected static string $resource = CargoResource::class;

    public function mount(): void
    {
        parent::mount();

        $url = $this->autoOrderUrlWhenNeeded();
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

    protected function autoOrderUrlWhenNeeded(): ?string
    {
        $supplierId = $this->supplierIdForAutoOrder();
        if ($supplierId === null) {
            return null;
        }

        return CargoResource::getUrl('create').'?'.http_build_query([
            'auto_order' => 1,
            'supplier_id' => $supplierId,
        ]);
    }

    protected function supplierIdForAutoOrder(): ?int
    {
        $defaultSupplierId = CargoResource::defaultSupplierId();
        if ($defaultSupplierId !== null && $this->supplierHasAutoOrderAmounts($defaultSupplierId)) {
            return $defaultSupplierId;
        }

        $supplierIds = Supplier::query()
            ->orderBy('name')
            ->pluck('id');

        foreach ($supplierIds as $supplierId) {
            $id = (int) $supplierId;
            if ($this->supplierHasAutoOrderAmounts($id)) {
                return $id;
            }
        }

        return null;
    }

    protected function supplierHasAutoOrderAmounts(int $supplierId): bool
    {
        foreach (CargoResource::lowStockDefaultOrderAmounts($supplierId) as $amount) {
            if ((int) $amount > 0) {
                return true;
            }
        }

        return false;
    }
}
