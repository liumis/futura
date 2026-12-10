<?php

namespace App\Filament\Admin\Resources\Contacts\Concerns;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\OriginCountry;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

trait HandlesContactListDoubleClickCellEdit
{
    use HasDoubleClickCellEdit;

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return Contact::query()->find($key);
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
            'company_name' => [
                'label' => 'Company',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Company')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Contact $record): string => (string) $record->company_name,
                'save' => function (Contact $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['company_name' => trim($name)]);
                },
            ],
            'company_id' => [
                'label' => 'Company id',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Company id')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Contact $record): string => (string) $record->company_id,
                'save' => function (Contact $record, mixed $value): void {
                    $id = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['company_id' => trim($id)]);
                },
            ],
            'company_vat' => [
                'label' => 'VAT code',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('VAT code')
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?string => $record->company_vat,
                'save' => function (Contact $record, mixed $value): void {
                    $vat = $this->doubleClickValidate($value, ['nullable', 'string', 'max:255']);
                    $record->update([
                        'company_vat' => filled($vat) ? trim((string) $vat) : null,
                    ]);
                },
            ],
            'bank_account' => [
                'label' => 'IBAN',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('IBAN')
                    ->maxLength(34)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?string => $record->bank_account,
                'save' => function (Contact $record, mixed $value): void {
                    $iban = $this->doubleClickValidate($value, ['nullable', 'string', 'max:34']);
                    $record->update([
                        'bank_account' => filled($iban) ? trim((string) $iban) : null,
                    ]);
                },
            ],
            'bank_bic' => [
                'label' => 'BIC',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('BIC')
                    ->maxLength(11)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?string => $record->bank_bic,
                'save' => function (Contact $record, mixed $value): void {
                    $bic = $this->doubleClickValidate($value, ['nullable', 'string', 'max:11']);
                    $record->update([
                        'bank_bic' => filled($bic) ? trim((string) $bic) : null,
                    ]);
                },
            ],
            'company_country' => [
                'label' => 'Country',
                'form' => fn (): Select => Select::make('value')
                    ->label('Country')
                    ->options(fn (): array => OriginCountry::options())
                    ->searchable()
                    ->native(false),
                'fill' => fn (Contact $record): ?string => $record->company_country,
                'save' => function (Contact $record, mixed $value): void {
                    $country = $this->doubleClickValidate($value, ['nullable', 'string', 'max:255']);
                    $record->update([
                        'company_country' => filled($country) ? trim((string) $country) : null,
                    ]);
                },
            ],
            'company_email' => [
                'label' => 'Company email',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Company email')
                    ->email()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?string => $record->company_email,
                'save' => function (Contact $record, mixed $value): void {
                    $email = $this->doubleClickValidate($value, ['nullable', 'email', 'max:255']);
                    $record->update([
                        'company_email' => filled($email) ? strtolower(trim((string) $email)) : null,
                    ]);
                },
            ],
            'contact_name' => [
                'label' => 'Contact',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Contact')
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?string => $record->contact_name,
                'save' => function (Contact $record, mixed $value): void {
                    $name = $this->doubleClickValidate($value, ['nullable', 'string', 'max:255']);
                    $record->update([
                        'contact_name' => filled($name) ? trim((string) $name) : null,
                    ]);
                },
            ],
            'contact_email' => [
                'label' => 'Contact email',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Contact email')
                    ->email()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?string => $record->contact_email,
                'save' => function (Contact $record, mixed $value): void {
                    $email = $this->doubleClickValidate($value, ['nullable', 'email', 'max:255']);
                    $record->update([
                        'contact_email' => filled($email) ? strtolower(trim((string) $email)) : null,
                    ]);
                },
            ],
            'payment_term' => [
                'label' => 'Payment term',
                'description' => 'Number of days until payment is due (default '.Invoice::DEFAULT_PAYMENT_TERM_DAYS.').',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Payment term (days)')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->suffix('days')
                    ->placeholder((string) Invoice::DEFAULT_PAYMENT_TERM_DAYS)
                    ->autofocus(),
                'fill' => fn (Contact $record): ?int => $record->payment_term,
                'save' => function (Contact $record, mixed $value): void {
                    if ($value === null || $value === '') {
                        $record->update(['payment_term' => null]);

                        return;
                    }

                    $days = (int) $this->doubleClickValidate($value, ['required', 'integer', 'min:0']);
                    $record->update(['payment_term' => $days]);
                },
            ],
        ];
    }
}
