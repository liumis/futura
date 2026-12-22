<?php

namespace App\Filament\Admin\Resources\ActivityLogs;

use App\Filament\Admin\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Models\ActivityLog;
use App\Models\LoginIpBan;
use App\Models\User;
use App\Services\LoginIpBanService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

class ActivityLogResource extends Resource
{
    protected static ?string $model = ActivityLog::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Logs';

    protected static ?string $modelLabel = 'Log';

    protected static ?string $pluralModelLabel = 'Logs';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sortable(),

                Tables\Columns\TextColumn::make('user.email')
                    ->label('Email')
                    ->searchable()
                    ->sortable()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('via')
                    ->label('Via')
                    ->getStateUsing(function (ActivityLog $record): ?string {
                        $properties = is_array($record->properties) ? $record->properties : [];
                        $name = $properties['impersonator_name'] ?? null;
                        $email = $properties['impersonator_email'] ?? null;

                        if (filled($name) && filled($email)) {
                            return $name.' ('.$email.')';
                        }

                        if (filled($name)) {
                            return (string) $name;
                        }

                        if (filled($email)) {
                            return (string) $email;
                        }

                        return match ($properties['panel'] ?? null) {
                            'customer' => 'Customer',
                            'internal' => 'Internal',
                            default => null,
                        };
                    })
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('subject_label')
                    ->label('Invoice / subject')
                    ->getStateUsing(fn (ActivityLog $record): ?string => $record->subjectLabel())
                    ->placeholder('—')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $builder) use ($search): void {
                            $builder
                                ->where('description', 'like', '%'.$search.'%')
                                ->orWhere('properties->invoice_number', 'like', '%'.$search.'%')
                                ->orWhere('properties->invoice_id', 'like', '%'.$search.'%');
                        });
                    }),

                Tables\Columns\TextColumn::make('event_key')
                    ->label('Event')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('description')
                    ->wrap()
                    ->searchable(),

                Tables\Columns\TextColumn::make('ip_address')
                    ->label('IP')
                    ->searchable()
                    ->placeholder('—')
                    ->copyable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('user_agent')
                    ->label('User agent')
                    ->limit(40)
                    ->tooltip(fn (ActivityLog $record): ?string => $record->user_agent)
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('subject_type')
                    ->label('Subject type')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('subject_id')
                    ->label('Subject ID')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('created_at')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From'),
                        DatePicker::make('until')
                            ->label('Until'),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        if (blank($from) && blank($until)) {
                            return;
                        }

                        $column = $query->getModel()->qualifyColumn('created_at');
                        $timezone = (string) config('app.display_timezone');

                        if (filled($from)) {
                            $query->where($column, '>=', Carbon::parse((string) $from, $timezone)->startOfDay()->utc());
                        }

                        if (filled($until)) {
                            $query->where($column, '<=', Carbon::parse((string) $until, $timezone)->endOfDay()->utc());
                        }
                    }),

                SelectFilter::make('user_id')
                    ->label('Email')
                    ->relationship('user', 'email', fn (Builder $query) => $query->orderBy('email'))
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => (string) ($record->email ?? $record->name ?? '')),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('unblockIp')
                    ->label('Unblock')
                    ->icon('heroicon-o-lock-open')
                    ->iconButton()
                    ->color('success')
                    ->tooltip('Unblock IP')
                    ->requiresConfirmation()
                    ->modalHeading('Unblock IP')
                    ->modalDescription(fn (ActivityLog $record): string => 'Allow sign-in again from '.self::blockedIpFor($record).'?')
                    ->modalSubmitActionLabel('Unblock')
                    ->visible(fn (ActivityLog $record): bool => self::blockedBanFor($record) !== null
                        && (auth()->user()?->canUnblockLoginIps() ?? false))
                    ->action(function (ActivityLog $record): void {
                        $actor = auth()->user();
                        $ban = self::blockedBanFor($record);

                        if (! $actor instanceof User || ! $ban instanceof LoginIpBan) {
                            return;
                        }

                        app(LoginIpBanService::class)->unblock($ban, $actor);

                        Notification::make()
                            ->title('IP unblocked')
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    public static function blockedBanFor(ActivityLog $record): ?LoginIpBan
    {
        $ip = filled($record->ip_address) ? (string) $record->ip_address : null;

        if ($ip === null) {
            $properties = is_array($record->properties) ? $record->properties : [];
            $ip = filled($properties['ip_address'] ?? null) ? (string) $properties['ip_address'] : null;
        }

        if ($ip === null) {
            return null;
        }

        $ban = LoginIpBan::query()
            ->where('ip_address', $ip)
            ->blocked()
            ->first();

        return $ban instanceof LoginIpBan ? $ban : null;
    }

    public static function blockedIpFor(ActivityLog $record): string
    {
        $ban = self::blockedBanFor($record);

        if ($ban instanceof LoginIpBan) {
            return (string) $ban->ip_address;
        }

        return (string) ($record->ip_address ?? '');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListActivityLogs::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['user', 'subject']);
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canAccessNavigationGroup(static::$navigationGroup) ?? false;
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
