<?php

namespace App\Filament\Admin\Pages;

use App\Models\MailTemplate;
use App\Models\ShippingSetting;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class ShippingSettings extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-8-tooth';

    protected static ?string $navigationLabel = 'Shipping settings';

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.admin.pages.shipping-settings';

    public function table(Table $table): Table
    {
        return $table
            ->query(ShippingSetting::query()->with('fulfillmentMailTemplate'))
            ->heading('Shipping providers')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\IconColumn::make('is_default')
                    ->label('Default')
                    ->boolean()
                    ->sortable(),

                Tables\Columns\TextColumn::make('items_on_euroaluse')
                    ->label('Items on euroaluse')
                    ->sortable(),

                Tables\Columns\TextColumn::make('euroaluse_price')
                    ->label('Euroaluse price')
                    ->money(Money::currency())
                    ->sortable(),

                Tables\Columns\TextColumn::make('default_buffer')
                    ->label('Default buffer')
                    ->sortable(),

                Tables\Columns\TextColumn::make('fulfillment_warehouse_email')
                    ->label('Warehouse email')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('fulfillment_from_email')
                    ->label('From email')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('fulfillment_cc_email')
                    ->label('CC email')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('fulfillmentMailTemplate.name')
                    ->label('Mail template')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->model(ShippingSetting::class)
                    ->label('Add provider')
                    ->modalHeading('Add shipping provider')
                    ->schema(self::providerFormSchema())
                    ->mutateFormDataUsing(fn (array $data): array => self::normalizeProviderFormData($data))
                    ->successNotificationTitle('Shipping provider created'),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading(fn (ShippingSetting $record): string => 'Edit: '.$record->name)
                    ->schema(self::providerFormSchema())
                    ->mutateFormDataUsing(fn (array $data): array => self::normalizeProviderFormData($data))
                    ->successNotificationTitle('Shipping provider updated'),
                DeleteAction::make()
                    ->visible(fn (): bool => ShippingSetting::query()->count() > 1)
                    ->successNotificationTitle('Shipping provider deleted'),
            ])
            ->defaultSort('name');
    }

    /**
     * @return array<int, Component>
     */
    public static function providerFormSchema(): array
    {
        return [
            TextInput::make('name')
                ->label('Provider name')
                ->required()
                ->maxLength(255),

            Toggle::make('is_default')
                ->label('Default provider')
                ->helperText('Used for fulfillment emails when no other provider is selected.')
                ->default(false),

            TextInput::make('items_on_euroaluse')
                ->label('Items on euroaluse')
                ->numeric()
                ->integer()
                ->minValue(1)
                ->default(1)
                ->required(),

            TextInput::make('euroaluse_price')
                ->label('Euroaluse price')
                ->numeric()
                ->minValue(0)
                ->step(0.01)
                ->default(0)
                ->required(),

            TextInput::make('default_buffer')
                ->label('Default buffer')
                ->numeric()
                ->integer()
                ->minValue(0)
                ->default(0)
                ->required(),

            TextInput::make('fulfillment_warehouse_email')
                ->label('Fulfillment warehouse email')
                ->email()
                ->maxLength(255)
                ->helperText('To: recipient when an order is approved.'),

            TextInput::make('fulfillment_from_email')
                ->label('From email')
                ->email()
                ->maxLength(255)
                ->helperText('Optional. Defaults to the logged-in user email if empty.'),

            TextInput::make('fulfillment_cc_email')
                ->label('CC email')
                ->maxLength(255)
                ->helperText('Optional. Separate multiple addresses with commas.'),

            Select::make('fulfillment_mail_template_id')
                ->label('Fulfillment mail template')
                ->options(fn (): array => MailTemplate::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->native(false)
                ->helperText('Optional. Used for subject, from name, and email body when an order is approved.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeProviderFormData(array $data): array
    {
        $data['items_on_euroaluse'] = (int) ($data['items_on_euroaluse'] ?? 1);
        $data['default_buffer'] = (int) ($data['default_buffer'] ?? 0);

        foreach ([
            'fulfillment_warehouse_email',
            'fulfillment_from_email',
            'fulfillment_cc_email',
        ] as $emailField) {
            $data[$emailField] = filled($data[$emailField] ?? null)
                ? trim((string) $data[$emailField])
                : null;
        }

        $data['fulfillment_mail_template_id'] = filled($data['fulfillment_mail_template_id'] ?? null)
            ? (int) $data['fulfillment_mail_template_id']
            : null;

        if (! ShippingSetting::query()->exists()) {
            $data['is_default'] = true;
        }

        return $data;
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
    }
}
