<?php

namespace App\Filament\Admin\Resources\Users\Concerns;

use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Models\Invoice;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

trait HandlesUserListDoubleClickCellEdit
{
    use HasDoubleClickCellEdit;

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return User::query()->find($key);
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
            'full_name' => [
                'label' => 'Name',
                'description' => 'First word becomes first name; the rest becomes surname.',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Name')
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (User $record): string => $record->fullName(),
                'save' => function (User $record, mixed $value): void {
                    $full = trim((string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']));
                    $parts = preg_split('/\s+/u', $full, 2) ?: [$full];

                    $record->update([
                        'name' => (string) $parts[0],
                        'surname' => filled($parts[1] ?? null) ? trim((string) $parts[1]) : null,
                    ]);
                },
            ],
            'company_name' => [
                'label' => 'Company',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Company')
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (User $record): ?string => $record->company_name,
                'save' => function (User $record, mixed $value): void {
                    $company = $this->doubleClickValidate($value, ['nullable', 'string', 'max:255']);
                    $record->update([
                        'company_name' => filled($company) ? trim((string) $company) : null,
                    ]);
                },
            ],
            'email' => [
                'label' => 'Email',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->autofocus(),
                'fill' => fn (User $record): string => $record->email,
                'save' => function (User $record, mixed $value): void {
                    $email = (string) $this->doubleClickValidate($value, [
                        'required',
                        'email',
                        'max:255',
                        Rule::unique('users', 'email')->ignore($record->getKey()),
                    ]);
                    $record->update(['email' => strtolower(trim($email))]);
                },
            ],
            'payment_term' => [
                'label' => 'Payment term',
                'description' => 'Number of days (default '.Invoice::DEFAULT_PAYMENT_TERM_DAYS.').',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Payment term (days)')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->suffix('days')
                    ->placeholder((string) Invoice::DEFAULT_PAYMENT_TERM_DAYS)
                    ->autofocus(),
                'fill' => fn (User $record): int => $record->payment_term !== null
                    ? (int) $record->payment_term
                    : Invoice::DEFAULT_PAYMENT_TERM_DAYS,
                'save' => function (User $record, mixed $value): void {
                    if ($value === null || $value === '') {
                        $record->update(['payment_term' => Invoice::DEFAULT_PAYMENT_TERM_DAYS]);

                        return;
                    }

                    $days = (int) $this->doubleClickValidate($value, ['required', 'integer', 'min:0']);
                    $record->update(['payment_term' => $days]);
                },
            ],
        ];
    }
}
