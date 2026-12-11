<?php

namespace App\Filament\Admin\Resources\InvoiceCodes\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\InvoiceCodes\InvoiceCodeResource;
use App\Models\InvoiceCode;
use App\Services\InvoiceCodeImporter;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use App\Filament\Admin\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListInvoiceCodes extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = InvoiceCodeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('importDefaults')
                ->label('Import default codes')
                ->icon('heroicon-o-arrow-down-tray')
                ->requiresConfirmation()
                ->modalHeading('Import default invoice codes')
                ->modalDescription('Import the standard Lithuanian invoice code list. Existing codes with the same code will be updated.')
                ->action(function (): void {
                    $result = InvoiceCodeImporter::importFromFile(database_path('data/invoice_codes.txt'));

                    Notification::make()
                        ->title('Invoice codes imported')
                        ->body($result['total'].' codes processed ('.$result['created'].' created, '.$result['updated'].' updated).')
                        ->success()
                        ->send();
                }),
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return InvoiceCode::query()->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'name' => [
                'label' => 'Name',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Name')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (InvoiceCode $record): string => (string) $record->name,
                'save' => function (InvoiceCode $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['name' => $name]);
                },
            ],
        ];
    }
}
