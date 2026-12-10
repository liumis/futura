<?php

namespace App\Filament\Admin\Resources\Cargos\Concerns;

use App\Enums\CargoStatus;
use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Models\Cargo;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

trait HandlesCargoListDoubleClickCellEdit
{
    use HasDoubleClickCellEdit;

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Cargo::query()->find($key);
    }

    /**
     * @return array<string, array{
     *     label: string,
     *     form?: mixed,
     *     fill?: \Closure,
     *     save?: \Closure,
     *     can?: \Closure,
     *     description?: mixed
     * }>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'tracking' => [
                'label' => 'Order / Invoice no',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Order / Invoice no')
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Cargo $record): ?string => $record->tracking,
                'can' => fn (Cargo $record): bool => $record->status !== CargoStatus::Received,
                'save' => function (Cargo $record, mixed $value): void {
                    $tracking = $this->doubleClickValidate($value, ['nullable', 'string', 'max:255']);
                    $record->update([
                        'tracking' => filled($tracking) ? trim((string) $tracking) : null,
                    ]);
                },
            ],
        ];
    }
};
