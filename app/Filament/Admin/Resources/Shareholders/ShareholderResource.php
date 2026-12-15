<?php

namespace App\Filament\Admin\Resources\Shareholders;

use App\Filament\Admin\Support\DoubleClickCellEdit;
use App\Models\Document;
use App\Models\Shareholder;
use App\Support\UploadLimits;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use UnitEnum;

class ShareholderResource extends Resource
{
    protected static ?string $model = Shareholder::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office';

    protected static ?string $navigationLabel = 'Shareholders';

    protected static ?string $modelLabel = 'Shareholder';

    protected static ?string $pluralModelLabel = 'Shareholders';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->label('Name / company')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('company_code')
                    ->label('Company code')
                    ->maxLength(64)
                    ->helperText('Foreign / company registration code from the share certificate.'),

                Forms\Components\TextInput::make('certificate_number')
                    ->label('Certificate number')
                    ->maxLength(64)
                    ->helperText('From the share certificate (akcijų sertifikatas).'),

                Forms\Components\DatePicker::make('certificate_issued_at')
                    ->label('Certificate issued')
                    ->native(false),

                Forms\Components\TextInput::make('shares_count')
                    ->label('Shares (units)')
                    ->numeric()
                    ->integer()
                    ->minValue(0),

                Forms\Components\TextInput::make('share_nominal_value')
                    ->label('Nominal value / share')
                    ->numeric()
                    ->minValue(0)
                    ->step(0.01)
                    ->prefix('€'),

                Forms\Components\TextInput::make('shareholder_percentage')
                    ->label('Shareholder percent')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.01)
                    ->suffix('%')
                    ->required()
                    ->helperText('Set to 100% for the sole shareholder (voting rights on the certificate).'),

                Forms\Components\TextInput::make('email')
                    ->email()
                    ->maxLength(255),

                Forms\Components\TextInput::make('phone')
                    ->tel()
                    ->maxLength(50),

                Forms\Components\TextInput::make('bank_account')
                    ->label('Bank account')
                    ->maxLength(255),

                Forms\Components\FileUpload::make('certificate_upload')
                    ->label('Share certificate (confirming document)')
                    ->helperText(UploadLimits::withExistingNote('PDF of the share certificate (akcijų sertifikatas). Replaces the linked confirming document.'))
                    ->acceptedFileTypes(['application/pdf'])
                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                    ->disk('local')
                    ->directory('shareholder-certificates')
                    ->visibility('private')
                    ->dehydrated(false)
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('certificate_link')
                    ->label('Current certificate')
                    ->content(function (?Shareholder $record): HtmlString|string {
                        if ($record === null) {
                            return '—';
                        }

                        $document = $record->shareCertificateDocument;
                        if (! $document instanceof Document) {
                            return 'No confirming document attached yet.';
                        }

                        $label = e($document->name ?: 'Share certificate');
                        $url = $document->displayFileUrl();

                        if (! filled($url)) {
                            return $document->name ?: 'Share certificate';
                        }

                        return new HtmlString(
                            '<a href="'.e($url).'" target="_blank" rel="noopener" class="text-primary-600 underline">'.$label.'</a>'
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
                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('name')
                        ->label('Name / company')
                        ->searchable()
                        ->sortable(),
                    'name',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('company_code')
                        ->label('Company code')
                        ->placeholder('—')
                        ->toggleable(),
                    'company_code',
                ),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('certificate_number')
                        ->label('Certificate #')
                        ->placeholder('—')
                        ->toggleable(),
                    'certificate_number',
                ),

                Tables\Columns\TextColumn::make('certificate_issued_at')
                    ->label('Issued')
                    ->date()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('shares_count')
                    ->label('Shares')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('shareholder_percentage')
                    ->label('Shareholder percent')
                    ->suffix('%')
                    ->sortable(),

                Tables\Columns\IconColumn::make('share_certificate_document_id')
                    ->label('Certificate')
                    ->boolean()
                    ->getStateUsing(fn (Shareholder $record): bool => $record->share_certificate_document_id !== null)
                    ->trueIcon('heroicon-o-document-check')
                    ->falseIcon('heroicon-o-document')
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->url(function (Shareholder $record): ?string {
                        $document = $record->shareCertificateDocument;

                        return $document instanceof Document ? $document->displayFileUrl() : null;
                    })
                    ->openUrlInNewTab()
                    ->tooltip(function (Shareholder $record): ?string {
                        $document = $record->shareCertificateDocument;

                        return $document instanceof Document && filled($document->displayFileUrl())
                            ? 'Open certificate'
                            : null;
                    }),

                DoubleClickCellEdit::enable(
                    Tables\Columns\TextColumn::make('email')
                        ->searchable()
                        ->placeholder('—'),
                    'email',
                ),

                Tables\Columns\TextColumn::make('phone')
                    ->searchable()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('bank_account')
                    ->label('Bank account')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->defaultSort('name')
            ->recordUrl(null)
            ->recordAction(null)
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('shareCertificateDocument');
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
            'index' => Pages\ListShareholders::route('/'),
            'create' => Pages\CreateShareholder::route('/create'),
            'edit' => Pages\EditShareholder::route('/{record}/edit'),
        ];
    }
}
