<?php

namespace App\Filament\Admin\Resources\RegularPayments;

use App\Enums\RegularPaymentPeriodicity;
use App\Filament\Admin\Resources\RegularPayments\Pages\CreateRegularPayment;
use App\Filament\Admin\Resources\RegularPayments\Pages\EditRegularPayment;
use App\Filament\Admin\Resources\RegularPayments\Pages\ListRegularPayments;
use App\Models\RegularPayment;
use App\Models\RegularPaymentPeriod;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use UnitEnum;

class RegularPaymentResource extends Resource
{
    protected static ?string $model = RegularPayment::class;

    protected static ?string $slug = 'regular-payments';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?string $navigationLabel = 'Regular payments';

    protected static ?string $modelLabel = 'Regular payment';

    protected static ?string $pluralModelLabel = 'Regular payments';

    protected static string|UnitEnum|null $navigationGroup = 'Finances';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->label('Payment')
                    ->required()
                    ->maxLength(255)
                    ->helperText('What this payment is, for example office lease or insurance.')
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('payee')
                    ->label('Payee')
                    ->maxLength(255),

                Forms\Components\Select::make('periodicity')
                    ->label('Periodicity')
                    ->options(RegularPaymentPeriodicity::options())
                    ->default(RegularPaymentPeriodicity::Monthly->value)
                    ->required()
                    ->native(false),

                Forms\Components\Toggle::make('fixed_price')
                    ->label('Fixed price')
                    ->default(true)
                    ->live()
                    ->helperText('Turn off when the amount changes each period.'),

                Forms\Components\TextInput::make('amount')
                    ->label('Amount')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->required(fn (Get $get): bool => (bool) $get('fixed_price'))
                    ->visible(fn (Get $get): bool => (bool) $get('fixed_price'))
                    ->dehydrated(fn (Get $get): bool => (bool) $get('fixed_price')),

                Forms\Components\DatePicker::make('starts_on')
                    ->label('First payment')
                    ->native(false)
                    ->required(),

                Forms\Components\DatePicker::make('ends_on')
                    ->label('Payments end')
                    ->native(false)
                    ->required()
                    ->afterOrEqual('starts_on')
                    ->helperText('Last payment date. For a fixed installment this is the contract end.'),

                Forms\Components\TextInput::make('notify_days_before')
                    ->label('Notify days before')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->maxValue(60)
                    ->default(7)
                    ->required(),

                Forms\Components\Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),

                Forms\Components\Textarea::make('notes')
                    ->label('Notes')
                    ->rows(3)
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('periods')
                    ->label('Periods')
                    ->visibleOn('edit')
                    ->content(function (?RegularPayment $record): HtmlString|string {
                        if (! $record instanceof RegularPayment) {
                            return '—';
                        }

                        $rows = $record->periods()->get()
                            ->filter(fn ($period): bool => $period instanceof RegularPaymentPeriod)
                            ->map(function (RegularPaymentPeriod $period) use ($record): string {
                                $amount = $period->amount !== null
                                    ? e(Money::format($period->amount))
                                    : ($record->fixed_price ? '—' : 'Enter amount');
                                $state = $period->paid_at !== null
                                    ? 'Paid'
                                    : ($period->needsAmount() ? 'Amount needed' : 'Open');

                                return '<tr>'
                                    .'<td class="py-1 pr-4">'.e($period->period_key).'</td>'
                                    .'<td class="py-1 pr-4">'.e($period->dueDateString() ?? '—').'</td>'
                                    .'<td class="py-1 pr-4">'.$amount.'</td>'
                                    .'<td class="py-1">'.e($state).'</td>'
                                    .'</tr>';
                            })->implode('');

                        if ($rows === '') {
                            return 'No periods yet.';
                        }

                        return new HtmlString(
                            '<table class="w-full text-sm"><thead><tr>'
                            .'<th class="pb-1 pr-4 text-left font-medium">Period</th>'
                            .'<th class="pb-1 pr-4 text-left font-medium">Due</th>'
                            .'<th class="pb-1 pr-4 text-left font-medium">Amount</th>'
                            .'<th class="pb-1 text-left font-medium">Status</th>'
                            .'</tr></thead><tbody>'.$rows.'</tbody></table>'
                        );
                    })
                    ->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Payment')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('payee')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('periodicity')
                    ->formatStateUsing(fn (RegularPaymentPeriodicity|string|null $state): string => $state instanceof RegularPaymentPeriodicity
                        ? $state->label()
                        : (RegularPaymentPeriodicity::tryFrom((string) $state)?->label() ?? '—'))
                    ->sortable(),

                Tables\Columns\TextColumn::make('amount')
                    ->label('Amount')
                    ->getStateUsing(fn (RegularPayment $record): string => $record->fixed_price && $record->amount !== null
                        ? Money::format($record->amount)
                        : 'Variable')
                    ->sortable(),

                Tables\Columns\TextColumn::make('next_due')
                    ->label('Next due')
                    ->getStateUsing(fn (RegularPayment $record): string => $record->nextOpenPeriod()?->dueDateString() ?? '—'),

                Tables\Columns\TextColumn::make('ends_on')
                    ->label('Payments end')
                    ->date('Y-m-d')
                    ->sortable(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('periodicity')
                    ->options(RegularPaymentPeriodicity::options())
                    ->native(false),
                TernaryFilter::make('fixed_price')
                    ->label('Fixed price')
                    ->placeholder('All')
                    ->trueLabel('Fixed price')
                    ->falseLabel('Variable amount'),
                TernaryFilter::make('is_active')
                    ->label('Active')
                    ->placeholder('All')
                    ->trueLabel('Active')
                    ->falseLabel('Inactive'),
            ])
            ->recordActions([
                static::recordPeriodAction(),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function recordPeriodAction(): Action
    {
        return Action::make('recordPeriod')
            ->label('Record period')
            ->icon('heroicon-o-pencil-square')
            ->modalHeading('Record period')
            ->schema([
                Forms\Components\Select::make('period_id')
                    ->label('Period')
                    ->options(fn (RegularPayment $record): array => $record->periods()
                        ->get()
                        ->filter(fn ($period): bool => $period instanceof RegularPaymentPeriod)
                        ->mapWithKeys(fn (RegularPaymentPeriod $period): array => [
                            $period->getKey() => $period->period_key.' · '.($period->dueDateString() ?? '—'),
                        ])
                        ->all())
                    ->required()
                    ->native(false),
                Forms\Components\TextInput::make('amount')
                    ->label('Amount')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix(Money::prefix())
                    ->required(fn (RegularPayment $record): bool => ! $record->fixed_price),
                Forms\Components\TextInput::make('note')
                    ->label('Note')
                    ->maxLength(255),
                Forms\Components\Toggle::make('paid')
                    ->label('Paid')
                    ->default(true),
            ])
            ->action(function (RegularPayment $record, array $data): void {
                $period = $record->periods()->whereKey($data['period_id'] ?? 0)->first();
                if (! $period instanceof RegularPaymentPeriod) {
                    Notification::make()->title('Period not found')->danger()->send();

                    return;
                }

                $amount = filled($data['amount'] ?? null) ? (float) $data['amount'] : null;
                if (! $record->fixed_price && $amount === null) {
                    Notification::make()->title('Enter the amount for this period')->danger()->send();

                    return;
                }

                $period->setRelation('regularPayment', $record);
                $period->record($amount, isset($data['note']) ? (string) $data['note'] : null, (bool) ($data['paid'] ?? false));

                Notification::make()->title('Period saved')->success()->send();
            });
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canEdit($record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function canDelete($record): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRegularPayments::route('/'),
            'create' => CreateRegularPayment::route('/create'),
            'edit' => EditRegularPayment::route('/{record}/edit'),
        ];
    }
}
