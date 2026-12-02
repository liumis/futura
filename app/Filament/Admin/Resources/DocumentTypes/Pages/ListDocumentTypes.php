<?php

namespace App\Filament\Admin\Resources\DocumentTypes\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\DocumentTypes\DocumentTypeResource;
use App\Models\DocumentType;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Model;

class ListDocumentTypes extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = DocumentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return DocumentType::query()->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'name' => [
                'label' => 'Document type',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Document type')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (DocumentType $record): string => (string) $record->name,
                'save' => function (DocumentType $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['name' => $name]);
                },
            ],
        ];
    }
}
