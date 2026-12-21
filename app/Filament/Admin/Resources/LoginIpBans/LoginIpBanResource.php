<?php

namespace App\Filament\Admin\Resources\LoginIpBans;

use App\Filament\Admin\Resources\LoginIpBans\Pages\ListLoginIpBans;
use App\Models\LoginIpBan;
use App\Services\LoginIpBanService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class LoginIpBanResource extends Resource
{
    protected static ?string $model = LoginIpBan::class;

    protected static ?string $slug = 'blocked-ips';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-no-symbol';

    protected static ?string $navigationLabel = 'Blocked IPs';

    protected static ?string $modelLabel = 'Blocked IP';

    protected static ?string $pluralModelLabel = 'Blocked IPs';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('ip_address')
                    ->label('IP')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (LoginIpBan $record): string => $record->isBlocked() ? 'Blocked' : 'Unblocked')
                    ->color(fn (LoginIpBan $record): string => $record->isBlocked() ? 'danger' : 'success'),

                Tables\Columns\TextColumn::make('failed_attempts')
                    ->label('Failed attempts')
                    ->sortable(),

                Tables\Columns\TextColumn::make('last_identifier')
                    ->label('Last login')
                    ->placeholder('—')
                    ->searchable(),

                Tables\Columns\TextColumn::make('banned_at')
                    ->label('Blocked at')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('unblocked_at')
                    ->label('Unblocked at')
                    ->dateTime()
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('unblockedBy.email')
                    ->label('Unblocked by')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'blocked' => 'Blocked',
                        'unblocked' => 'Unblocked',
                    ])
                    ->default('blocked')
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'blocked' => $query->whereNotNull('banned_at')->whereNull('unblocked_at'),
                            'unblocked' => $query->whereNotNull('unblocked_at'),
                            default => $query,
                        };
                    }),
            ])
            ->defaultSort('banned_at', 'desc')
            ->recordActions([
                Action::make('unblock')
                    ->label('Unblock')
                    ->icon('heroicon-o-lock-open')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Unblock IP')
                    ->modalDescription(fn (LoginIpBan $record): string => 'Allow sign-in again from '.$record->ip_address.'?')
                    ->modalSubmitActionLabel('Unblock')
                    ->visible(fn (LoginIpBan $record): bool => $record->isBlocked()
                        && (auth()->user()?->canUnblockLoginIps() ?? false))
                    ->action(function (LoginIpBan $record): void {
                        $actor = auth()->user();

                        if ($actor === null) {
                            return;
                        }

                        app(LoginIpBanService::class)->unblock($record, $actor);

                        Notification::make()
                            ->title('IP unblocked')
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLoginIpBans::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('unblockedBy');
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canUnblockLoginIps() ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }
}
