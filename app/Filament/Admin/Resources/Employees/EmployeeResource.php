<?php

namespace App\Filament\Admin\Resources\Employees;

use App\Enums\EmployeeNpdType;
use App\Enums\EmployeeStatus;
use App\Filament\Admin\Pages\AbsenceCalendar;
use App\Filament\Admin\Resources\EmployeeContracts\EmployeeContractEndAction;
use App\Filament\Admin\Support\EmployeePaymentsList;
use App\Models\Employee;
use App\Models\User;
use App\Models\Document;
use App\Models\EmployeeChild;
use App\Services\AnnualLeaveBalance;
use App\Services\AnnualLeaveCalculator;
use App\Services\ParentalLeaveCalculator;
use App\Support\UploadLimits;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use UnitEnum;

class EmployeeResource extends Resource
{
    protected static ?string $model = Employee::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static ?string $navigationLabel = 'Employees';

    protected static ?string $modelLabel = 'Employee';

    protected static ?string $pluralModelLabel = 'Employees';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->label('Name')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('surname')
                    ->label('Surname')
                    ->required()
                    ->maxLength(255),

                Forms\Components\DatePicker::make('birthdate')
                    ->label('Birthdate'),

                Forms\Components\TextInput::make('position')
                    ->label('Position (LT)')
                    ->maxLength(255)
                    ->helperText('Used on Lithuanian contracts and PDFs.'),

                Forms\Components\TextInput::make('position_en')
                    ->label('Position (EN)')
                    ->maxLength(255),

                Forms\Components\Select::make('status')
                    ->label('Status')
                    ->options(EmployeeStatus::options())
                    ->default(EmployeeStatus::Active->value)
                    ->required()
                    ->native(false),

                Forms\Components\TextInput::make('email')
                    ->label('Personal email')
                    ->email()
                    ->maxLength(255),

                Forms\Components\TextInput::make('company_email')
                    ->label('Company email')
                    ->email()
                    ->maxLength(255),

                Forms\Components\TextInput::make('phone')
                    ->tel()
                    ->maxLength(50),

                Forms\Components\TextInput::make('bank_account')
                    ->label('Bank account')
                    ->maxLength(255),

                Grid::make(3)
                    ->schema([
                        Forms\Components\DatePicker::make('contract_start_date')
                            ->label('Contract start date')
                            ->native(false),

                        Forms\Components\DatePicker::make('contract_end_date')
                            ->label('End date')
                            ->helperText('Only for a fixed-term contract.')
                            ->native(false),

                        Forms\Components\DatePicker::make('contract_signed_date')
                            ->label('Signed date')
                            ->helperText('Date the contract was signed.')
                            ->native(false),
                    ])
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('annual_leave_balance')
                    ->label('Annual leave')
                    ->content(fn (?Employee $record): string => $record instanceof Employee
                        ? self::annualLeaveSummary($record)
                        : 'Save the employee to see the balance.')
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('parental_leave_balance')
                    ->label('Tėvadienis / Mamadienis')
                    ->content(fn (?Employee $record): string => $record instanceof Employee
                        ? self::parentalLeaveSummary($record)
                        : 'Save the employee to see the balance.')
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('unused_annual_leave_recorded')
                    ->label('Unused leave at termination')
                    ->visible(fn (?Employee $record): bool => $record?->recordedUnusedLeaveContract() !== null)
                    ->content(function (?Employee $record): string {
                        $contract = $record?->recordedUnusedLeaveContract();
                        if ($contract === null) {
                            return '—';
                        }

                        $date = filled($contract->termination_date)
                            ? Carbon::parse($contract->termination_date)->toDateString()
                            : '—';

                        return AnnualLeaveBalance::formatUnusedDays(
                            (float) $contract->unused_annual_leave_days,
                            (float) $contract->annual_leave_accrued_days,
                            (float) $contract->annual_leave_used_days,
                        ).' as of '.$date.'.';
                    })
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('address')
                    ->label('Residential address')
                    ->rows(2)
                    ->maxLength(2000)
                    ->columnSpanFull(),

                Forms\Components\Select::make('user_id')
                    ->label('Login user')
                    ->relationship('user', 'email')
                    ->getOptionLabelFromRecordUsing(fn (User $record): string => filled(trim($record->fullName()))
                        ? $record->fullName().' ('.$record->email.')'
                        : (string) ($record->email ?? ''))
                    ->searchable(['name', 'surname', 'email'])
                    ->preload()
                    ->nullable()
                    ->native(false)
                    ->helperText('Link this employee to a system user so they can receive confirmation notifications.'),

                Forms\Components\TextInput::make('working_time_percentage')
                    ->label('Working time')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.01)
                    ->default(100)
                    ->suffix('%')
                    ->required(),

                Forms\Components\TextInput::make('shareholder_percentage')
                    ->label('Shareholder')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->step(0.01)
                    ->suffix('%'),

                Forms\Components\Checkbox::make('is_general_manager')
                    ->label('General manager')
                    ->default(false)
                    ->columnSpanFull(),

                Section::make('VMI')
                    ->description('Payroll tax flags used for NPD / GPM and II pillar when calculating net pay.')
                    ->schema([
                        Forms\Components\Select::make('npd_type')
                            ->label('NPD')
                            ->options(EmployeeNpdType::options())
                            ->default(EmployeeNpdType::Standard->value)
                            ->required()
                            ->native(false)
                            ->helperText('Usual VMI groups: standard formula, or disability / participation 0–25% (€1,127) and 30–55% (€1,057).'),

                        Forms\Components\Toggle::make('second_pillar_enrolled')
                            ->label('II pillar (Sodra)')
                            ->live()
                            ->default(false),

                        Forms\Components\Select::make('second_pillar_rate')
                            ->label('II pillar rate')
                            ->options([
                                '0.0240' => '2.4%',
                                '0.0300' => '3%',
                            ])
                            ->default('0.0300')
                            ->native(false)
                            ->visible(fn (Get $get): bool => (bool) $get('second_pillar_enrolled'))
                            ->required(fn (Get $get): bool => (bool) $get('second_pillar_enrolled'))
                            ->dehydrated(fn (Get $get): bool => (bool) $get('second_pillar_enrolled'))
                            ->formatStateUsing(function (mixed $state): ?string {
                                if ($state === null || $state === '') {
                                    return null;
                                }

                                return number_format((float) $state, 4, '.', '');
                            }),
                    ])
                    ->columns(['default' => 1, 'md' => 3])
                    ->columnSpanFull(),

                Section::make('Children')
                    ->description('Used for Tėvadienis / Mamadienis (DK 138§3): children under 12, or disabled under 18. Birth certificate scans are stored on SharePoint.')
                    ->schema([
                        Forms\Components\Repeater::make('children')
                            ->relationship()
                            ->label('')
                            ->schema([
                                Forms\Components\Hidden::make('id'),
                                Forms\Components\Hidden::make('birth_certificate_document_id'),
                                Forms\Components\DatePicker::make('birthdate')
                                    ->label('Birthdate')
                                    ->required()
                                    ->native(false),
                                Forms\Components\Toggle::make('has_disability')
                                    ->label('Disability (until 18)')
                                    ->default(false)
                                    ->inline(false),
                                Forms\Components\FileUpload::make('birth_certificate_upload')
                                    ->label('Birth certificate scan')
                                    ->helperText(UploadLimits::withExistingNote(
                                        'PDF or image scan (gimimo liudijimas). Stored on SharePoint; replaces the previous scan for this child.'
                                    ))
                                    ->acceptedFileTypes([
                                        'application/pdf',
                                        'image/jpeg',
                                        'image/png',
                                    ])
                                    ->maxSize(UploadLimits::MAX_KILOBYTES)
                                    ->disk('local')
                                    ->directory('birth-certificates')
                                    ->visibility('private')
                                    ->dehydrated(false)
                                    ->columnSpanFull(),
                                Forms\Components\Placeholder::make('birth_certificate_link')
                                    ->label('Current scan')
                                    ->content(function (Get $get): HtmlString|string {
                                        $documentId = $get('birth_certificate_document_id');
                                        $document = filled($documentId)
                                            ? Document::query()->find((int) $documentId)
                                            : null;

                                        if (! $document instanceof Document && filled($get('id'))) {
                                            $document = EmployeeChild::query()
                                                ->with('birthCertificateDocument')
                                                ->find((int) $get('id'))
                                                ?->birthCertificateDocument;
                                        }

                                        if (! $document instanceof Document) {
                                            return 'No birth certificate attached yet.';
                                        }

                                        $label = e($document->name ?: 'Birth certificate');
                                        $url = $document->sharepointViewUrl() ?: $document->displayFileUrl();

                                        if (! filled($url)) {
                                            return $document->name ?: 'Birth certificate';
                                        }

                                        return new HtmlString(
                                            '<a href="'.e($url).'" target="_blank" rel="noopener" class="text-primary-600 underline">'.$label.'</a>'
                                        );
                                    })
                                    ->columnSpanFull(),
                            ])
                            ->columns(2)
                            ->addActionLabel('Add child')
                            ->reorderable(false)
                            ->defaultItems(0)
                            ->columnSpanFull(),
                    ])
                    ->columnSpanFull(),

                Section::make('Requests')
                    ->description('Hiring, salary payment and NPD requests stored with this employee.')
                    ->schema([
                        Forms\Components\Placeholder::make('request_documents')
                            ->hiddenLabel()
                            ->content(fn (Employee $record): HtmlString => $record->requestDocumentsHtml()),
                    ])
                    ->visible(fn (?Employee $record): bool => $record instanceof Employee && $record->requestDocuments()->exists())
                    ->columnSpanFull(),
            ])
            ->columns(['default' => 1, 'md' => 2, 'lg' => 3]);
    }

    public static function annualLeaveLabel(Employee $employee): string
    {
        $balance = AnnualLeaveCalculator::calculate($employee, today());

        return $balance['ok'] ? self::formatDayCount((float) $balance['available_days']) : '—';
    }

    public static function annualLeaveSummary(Employee $employee): string
    {
        $balance = AnnualLeaveCalculator::calculate($employee, today());
        if (! $balance['ok']) {
            return (string) ($balance['message'] ?? 'Set a contract start date to calculate annual leave.');
        }

        return self::formatDayCount((float) $balance['available_days']).' available ('
            .self::formatDayCount((float) $balance['accrued_days']).' accrued, '
            .self::formatDayCount((float) $balance['used_days']).' used) as of '.$balance['as_of'].'.';
    }

    public static function parentalLeaveLabel(Employee $employee): string
    {
        $balance = ParentalLeaveCalculator::calculate($employee, today());

        return $balance['ok'] ? self::formatDayCount((float) $balance['available_days']) : '—';
    }

    public static function parentalLeaveSummary(Employee $employee): string
    {
        $balance = ParentalLeaveCalculator::calculate($employee, today());
        if (! $balance['ok']) {
            return (string) ($balance['message'] ?? 'No parental rest days.');
        }

        return self::formatDayCount((float) $balance['available_days']).' available in '
            .$balance['period_label'].' ('.$balance['period_from'].' – '.$balance['period_to'].'). '
            .$balance['rule_label'].'.';
    }

    private static function formatDayCount(float $days): string
    {
        $rounded = round($days, 2);
        $text = abs($rounded - round($rounded)) < 0.001
            ? (string) (int) round($rounded)
            : number_format($rounded, 2, '.', '');

        return $text.' d.';
    }

    public static function documentsAction(): Action
    {
        return Action::make('documents')
            ->label('Documents')
            ->icon('heroicon-m-folder')
            ->color('gray')
            ->url(fn (Employee $record): string => static::getUrl('documents', ['record' => $record]));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['children.birthCertificateDocument']))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('surname')
                    ->label('Surname')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('position')
                    ->label('Position')
                    ->getStateUsing(fn (Employee $record): ?string => $record->positionLabel())
                    ->searchable(['position', 'position_en'])
                    ->sortable()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state instanceof EmployeeStatus
                        ? $state->label()
                        : EmployeeStatus::tryFrom((string) $state)?->label() ?? (string) $state)
                    ->color(fn ($state): string => ($state instanceof EmployeeStatus
                        ? $state
                        : EmployeeStatus::tryFrom((string) $state)) === EmployeeStatus::Active
                        ? 'success'
                        : 'gray')
                    ->url(function (Employee $record): ?string {
                        if ($record->status !== EmployeeStatus::Inactive) {
                            return null;
                        }

                        return $record->displayedTerminationDocumentUrl();
                    })
                    ->openUrlInNewTab()
                    ->tooltip(function (Employee $record): ?string {
                        if ($record->status !== EmployeeStatus::Inactive) {
                            return null;
                        }

                        $date = $record->displayedTerminationDate();
                        $hasDoc = $record->displayedTerminationDocumentUrl() !== null;

                        if ($hasDoc && $date !== null) {
                            return 'Open termination document · ended '.$date;
                        }

                        if ($hasDoc) {
                            return 'Open termination document';
                        }

                        return $date !== null ? 'Terminated '.$date.' (no document linked)' : null;
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('annual_leave_remaining')
                    ->label('Leave left')
                    ->getStateUsing(fn (Employee $record): string => self::annualLeaveLabel($record))
                    ->tooltip(fn (Employee $record): string => self::annualLeaveSummary($record)),

                Tables\Columns\TextColumn::make('annual_leave_ten_day_block')
                    ->label('This year')
                    ->badge()
                    ->getStateUsing(function (Employee $record): string {
                        $balance = AnnualLeaveBalance::for($record);

                        if (! $balance['ok']) {
                            return '—';
                        }

                        return $balance['year_requirement_met'] ? 'Yes' : 'No';
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Yes' => 'success',
                        'No' => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (Employee $record): string => AnnualLeaveBalance::thisYearRequirementTooltip($record)),

                Tables\Columns\TextColumn::make('parental_leave_remaining')
                    ->label('Parent days')
                    ->getStateUsing(fn (Employee $record): string => self::parentalLeaveLabel($record))
                    ->description(function (Employee $record): ?string {
                        $balance = ParentalLeaveCalculator::calculate($record, today());

                        return $balance['ok'] ? (string) $balance['period_label'] : null;
                    })
                    ->tooltip(function (Employee $record): ?string {
                        $balance = ParentalLeaveCalculator::calculate($record, today());

                        if (! $balance['ok']) {
                            return null;
                        }

                        return (string) $balance['rule_label'].' · '
                            .self::formatDayCount((float) $balance['used_days']).' used of '
                            .self::formatDayCount((float) $balance['entitlement_days']);
                    }),

                Tables\Columns\TextColumn::make('termination_date')
                    ->label('Termination date')
                    ->getStateUsing(fn (Employee $record): ?string => $record->displayedTerminationDate())
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('contract_end_date', $direction);
                    }),

                Tables\Columns\TextColumn::make('termination_document')
                    ->label('Termination document')
                    ->html()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->getStateUsing(function (Employee $record): string {
                        $document = $record->displayedTerminationDocument();
                        if ($document === null) {
                            return '—';
                        }

                        $links = $document->attachedFileLinks();
                        if ($links === []) {
                            $url = $document->displayFileUrl();
                            $label = e($document->name ?: 'Termination document');

                            return $url
                                ? '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" class="text-primary-600 hover:underline dark:text-primary-400">'.$label.'</a>'
                                : $label;
                        }

                        $items = [];
                        foreach ($links as $file) {
                            $name = e((string) ($file['name'] ?? 'file'));
                            $url = filled($file['url'] ?? null) ? e((string) $file['url']) : null;
                            $items[] = $url !== null
                                ? '<a href="'.$url.'" target="_blank" rel="noopener noreferrer" class="text-primary-600 hover:underline dark:text-primary-400">'.$name.'</a>'
                                : $name;
                        }

                        return implode('<br>', $items);
                    })
                    ->placeholder('—'),

                Tables\Columns\ViewColumn::make('email')
                    ->label('Email')
                    ->view('filament.admin.components.employee-inline-emails')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(function (Builder $emails) use ($search): void {
                            $emails
                                ->where('email', 'like', '%'.$search.'%')
                                ->orWhere('company_email', 'like', '%'.$search.'%');
                        });
                    })
                    ->toggleable(),

                Tables\Columns\TextColumn::make('address')
                    ->label('Residential address')
                    ->limit(40)
                    ->tooltip(fn (Employee $record): ?string => filled($record->address) ? (string) $record->address : null)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('user.email')
                    ->label('Login user')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\ViewColumn::make('confirmations')
                    ->label('Confirmations')
                    ->view('filament.admin.components.employee-confirmations')
                    ->extraCellAttributes(['class' => 'ss-employee-confirmations-cell'])
                    ->toggleable(),

                Tables\Columns\IconColumn::make('is_general_manager')
                    ->label('General manager')
                    ->boolean()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\ViewColumn::make('related_links')
                    ->label('Related')
                    ->view('filament.admin.components.employee-related-links')
                    ->extraCellAttributes(['class' => 'ss-employee-related-cell']),
            ])
            ->recordClasses(fn (Employee $record): ?string => $record->status === EmployeeStatus::Inactive
                ? 'ss-employee-row--inactive'
                : null)
            ->recordUrl(null)
            ->recordAction(null)
            ->filters([
                Tables\Filters\Filter::make('show_archived')
                    ->label('Show archived')
                    ->toggle(),
            ], layout: FiltersLayout::AboveContent)
            ->recordActions([
                Action::make('calendar')
                    ->label('Calendar')
                    ->icon('heroicon-m-calendar-days')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Calendar')
                    ->url(fn (Employee $record): string => AbsenceCalendar::getUrl([
                        'employee_id' => $record->getKey(),
                    ]))
                    ->visible(fn (): bool => AbsenceCalendar::canAccess()),
                static::documentsAction()
                    ->iconButton()
                    ->tooltip('Documents'),
                Action::make('payments')
                    ->label('Payments')
                    ->icon('heroicon-m-banknotes')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Payments')
                    ->modalHeading(fn (Employee $record): string => 'Payments — '.$record->fullName())
                    ->modalContent(fn (Employee $record): Htmlable => new HtmlString(
                        view('filament.admin.components.employee-payments-modal', [
                            'rows' => EmployeePaymentsList::rowsFor($record),
                        ])->render()
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalWidth('5xl'),
                Action::make('payslips')
                    ->label('Payslips')
                    ->icon('heroicon-m-document-text')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Payslips')
                    ->url(fn (Employee $record): string => static::getUrl('payslips', ['record' => $record])),
                EmployeeContractEndAction::make()
                    ->icon('heroicon-m-x-circle')
                    ->iconButton()
                    ->tooltip('End contract'),
                EditAction::make()
                    ->icon('heroicon-m-pencil-square')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Edit'),
            ])
            ->recordActionsAlignment('start')
            ->recordActionsColumnLabel('Actions')
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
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
            'index' => Pages\ListEmployees::route('/'),
            'create' => Pages\CreateEmployee::route('/create'),
            'edit' => Pages\EditEmployee::route('/{record}/edit'),
            'payslips' => Pages\ManageEmployeePayslips::route('/{record}/payslips'),
            'documents' => Pages\ManageEmployeeDocuments::route('/{record}/documents'),
        ];
    }
}
