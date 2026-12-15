<?php

namespace App\Filament\Admin\Resources\Shareholders\Pages;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Filament\Admin\Resources\Shareholders\ShareholderResource;
use App\Models\Shareholder;
use Filament\Actions;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

class ListShareholders extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = ShareholderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Shareholder::query()->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'name' => [
                'label' => 'Name / company',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Name / company')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Shareholder $record): string => (string) $record->name,
                'save' => function (Shareholder $record, mixed $value): void {
                    $name = trim((string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']));
                    $record->update(['name' => $name]);
                },
            ],
            'company_code' => [
                'label' => 'Company code',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Company code')
                    ->maxLength(64)
                    ->autofocus(),
                'fill' => fn (Shareholder $record): ?string => filled($record->company_code) ? (string) $record->company_code : null,
                'save' => function (Shareholder $record, mixed $value): void {
                    $code = $this->doubleClickValidate($value, ['nullable', 'string', 'max:64']);
                    $record->update(['company_code' => filled($code) ? trim((string) $code) : null]);
                },
            ],
            'certificate_number' => [
                'label' => 'Certificate number',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Certificate number')
                    ->maxLength(64)
                    ->autofocus(),
                'fill' => fn (Shareholder $record): ?string => filled($record->certificate_number) ? (string) $record->certificate_number : null,
                'save' => function (Shareholder $record, mixed $value): void {
                    $number = $this->doubleClickValidate($value, ['nullable', 'string', 'max:64']);
                    $record->update(['certificate_number' => filled($number) ? trim((string) $number) : null]);
                },
            ],
            'email' => [
                'label' => 'Email',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Email')
                    ->email()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Shareholder $record): ?string => filled($record->email) ? (string) $record->email : null,
                'save' => function (Shareholder $record, mixed $value): void {
                    $email = $this->doubleClickValidate($value, ['nullable', 'email', 'max:255']);
                    $record->update(['email' => filled($email) ? trim((string) $email) : null]);
                },
            ],
        ];
    }
}
