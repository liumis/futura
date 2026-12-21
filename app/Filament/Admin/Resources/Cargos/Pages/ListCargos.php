<?php

namespace App\Filament\Admin\Resources\Cargos\Pages;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Concerns\HandlesCargoListDoubleClickCellEdit;
use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Models\Cargo;
use App\Models\Product;
use App\Services\FactoryOrderWindow;
use App\Services\WarehouseOrderSuggester;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

class ListCargos extends ListRecords
{
    use HandlesCargoListDoubleClickCellEdit;

    protected static string $resource = CargoResource::class;

    public ?int $quickViewCargoId = null;

    /** @var array<string, int> */
    public array $quickViewAmounts = [];

    /** @var array<string, string> */
    public array $quickViewNotes = [];

    public ?int $quickViewAddProductId = null;

    public function mount(): void
    {
        parent::mount();

        $url = CargoResource::autoOrderUrlWhenNeeded();
        if ($url !== null) {
            $this->redirect($url);
        }
    }

    public function startQuickView(Cargo $cargo): void
    {
        $cargo->loadMissing('cargoItems');

        $this->quickViewCargoId = (int) $cargo->id;
        $this->quickViewAmounts = [];
        $this->quickViewNotes = [];
        $this->quickViewAddProductId = null;

        foreach ($cargo->cargoItems as $item) {
            if ((int) $item->amount <= 0) {
                continue;
            }

            $this->quickViewAmounts[(string) $item->product_id] = (int) $item->amount;
            $this->quickViewNotes[(string) $item->product_id] = (string) ($item->notes ?? '');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function quickViewItems(Cargo $cargo): array
    {
        if ($this->quickViewCargoId !== (int) $cargo->id) {
            $this->startQuickView($cargo);
        }

        return FactoryOrderWindow::items($cargo, $this->quickViewAmounts, $this->quickViewNotes);
    }

    /**
     * @return array<int, string>
     */
    public function quickViewAddableProducts(Cargo $cargo): array
    {
        if (! $cargo->allowsLineEdit()) {
            return [];
        }

        if ($this->quickViewCargoId !== (int) $cargo->id) {
            $this->startQuickView($cargo);
        }

        return FactoryOrderWindow::addableProducts($cargo, $this->quickViewAmounts);
    }

    public function updateQuickViewMeters(int $productId, mixed $meters = null): void
    {
        $cargo = $this->quickViewCargo();
        if (! $cargo instanceof Cargo || ! $cargo->allowsLineEdit()) {
            return;
        }

        $product = Product::query()->find($productId);
        if (! $product instanceof Product) {
            return;
        }

        $rolls = FactoryOrderWindow::rollsFromMeters($product, $meters);
        if ($rolls <= 0) {
            $this->removeQuickViewLine($productId);

            return;
        }

        $this->quickViewAmounts[(string) $productId] = $rolls;
    }

    public function updateQuickViewNote(int $productId, mixed $note = null): void
    {
        $cargo = $this->quickViewCargo();
        if (! $cargo instanceof Cargo || ! $cargo->allowsLineEdit()) {
            return;
        }

        $this->quickViewNotes[(string) $productId] = trim((string) $note);
    }

    public function removeQuickViewLine(int $productId): void
    {
        $cargo = $this->quickViewCargo();
        if (! $cargo instanceof Cargo || ! $cargo->allowsLineEdit()) {
            return;
        }

        $this->quickViewAmounts = collect($this->quickViewAmounts)
            ->reject(fn (mixed $amount, int|string $id): bool => (int) $id === $productId)
            ->all();
        $this->quickViewNotes = collect($this->quickViewNotes)
            ->reject(fn (mixed $note, int|string $id): bool => (int) $id === $productId)
            ->all();
    }

    public function addQuickViewLine(): void
    {
        $cargo = $this->quickViewCargo();
        if (! $cargo instanceof Cargo || ! $cargo->allowsLineEdit()) {
            return;
        }

        $productId = (int) ($this->quickViewAddProductId ?? 0);
        $allowed = CargoResource::productIdsForSupplier($cargo->supplier_id ? (int) $cargo->supplier_id : null);

        if ($productId <= 0 || ! in_array($productId, $allowed, true)) {
            Notification::make()
                ->title('Select a product')
                ->warning()
                ->send();

            return;
        }

        $this->quickViewAmounts[(string) $productId] = max(1, (int) ($this->quickViewAmounts[(string) $productId] ?? 1));
        if (! array_key_exists((string) $productId, $this->quickViewNotes) || trim($this->quickViewNotes[(string) $productId]) === '') {
            $this->quickViewNotes[(string) $productId] = WarehouseOrderSuggester::DEFAULT_NOTE;
        }

        $this->quickViewAddProductId = null;
    }

    public function saveQuickView(Cargo $cargo): void
    {
        $cargo->refresh();

        if (! $cargo->allowsLineEdit()) {
            Notification::make()
                ->title('This factory order can no longer be edited')
                ->warning()
                ->send();

            throw new Halt;
        }

        if ($this->quickViewCargoId !== (int) $cargo->id) {
            $this->startQuickView($cargo);
        }

        $amounts = collect($this->quickViewAmounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->all();

        if ($amounts === []) {
            Notification::make()
                ->title('Add at least one line')
                ->warning()
                ->send();

            throw new Halt;
        }

        $costs = [];
        $cargo->loadMissing('cargoItems');
        foreach ($cargo->cargoItems as $item) {
            $costs[(string) $item->product_id] = $item->self_cost;
        }

        CargoResource::syncCargoItemsFromAmounts(
            $cargo,
            $amounts,
            $costs,
            $this->quickViewNotes,
        );

        Notification::make()
            ->title('Factory order updated')
            ->success()
            ->send();
    }

    protected function quickViewCargo(): ?Cargo
    {
        if ($this->quickViewCargoId === null) {
            return null;
        }

        return Cargo::query()->find($this->quickViewCargoId);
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
