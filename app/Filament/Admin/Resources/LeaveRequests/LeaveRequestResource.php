<?php

namespace App\Filament\Admin\Resources\LeaveRequests;

use App\Enums\EmployeeStatus;
use App\Enums\LeavePaymentTiming;
use App\Enums\LeaveRequestStatus;
use App\Filament\Admin\Pages\AbsenceCalendar;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Support\ConfirmationTooltip;
use App\Models\Document;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AnnualLeaveBalance;
use App\Services\LeavePaymentCalculationDocumentGenerator;
use App\Services\LeaveRequestConfirmer;
use App\Services\LeaveRequestDocumentGenerator;
use App\Services\LeaveRequestOrderDocumentGenerator;
use App\Services\LithuanianLeavePaymentCalculator;
use App\Services\ParentalLeaveCalculator;
use App\Support\LeaveRequestEmployeeSelection;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use UnitEnum;

class LeaveRequestResource extends Resource
{
    protected static ?string $model = LeaveRequest::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar';

    protected static ?string $navigationLabel = 'Leave requests';

    protected static ?string $modelLabel = 'Leave request';

    protected static ?string $pluralModelLabel = 'Leave requests';

    protected static string|UnitEnum|null $navigationGroup = 'Employees & contracts';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\Select::make('employee_id')
                    ->label('Employee')
                    ->relationship(
                        'employee',
                        'name',
                        function (Builder $query, Get $get): Builder {
                            if (! (bool) $get('show_inactive_employees')) {
                                $query->where('status', EmployeeStatus::Active);
                            }

                            return $query->orderBy('surname')->orderBy('name');
                        },
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Employee $employee): string => $employee->fullName()
                            .($employee->status === EmployeeStatus::Inactive ? ' (inactive)' : ''),
                    )
                    ->searchable(['name', 'surname', 'email'])
                    ->preload()
                    ->required()
                    ->native(false)
                    ->live()
                    ->default(fn (): ?int => LeaveRequestEmployeeSelection::currentEmployeeId())
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canSelectForOthers())
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false)
                    ->afterStateUpdated(function (mixed $state, Set $set, Get $get): void {
                        if (! LeaveRequestEmployeeSelection::shouldRequireSubjectApproval()) {
                            return;
                        }

                        $ownEmployeeId = LeaveRequestEmployeeSelection::currentEmployeeId();
                        $selectedId = (int) ($state ?? 0);

                        if ($selectedId <= 0 || $selectedId === (int) $ownEmployeeId) {
                            return;
                        }

                        $subjectUserId = LeaveRequestEmployeeSelection::subjectUserId($selectedId);

                        if ($subjectUserId === null) {
                            return;
                        }

                        $approvers = collect($get('extraApprovers') ?? [])
                            ->map(fn (mixed $id): int => (int) $id)
                            ->filter(fn (int $id): bool => $id > 0)
                            ->values()
                            ->all();

                        if (! in_array($subjectUserId, $approvers, true)) {
                            $approvers[] = $subjectUserId;
                            $set('extraApprovers', $approvers);
                        }
                    })
                    ->helperText(function (Get $get): ?string {
                        if (! LeaveRequestEmployeeSelection::shouldRequireSubjectApproval()) {
                            return null;
                        }

                        $ownEmployeeId = LeaveRequestEmployeeSelection::currentEmployeeId();
                        $selectedId = (int) ($get('employee_id') ?? 0);

                        if ($selectedId <= 0 || $selectedId === (int) $ownEmployeeId) {
                            return null;
                        }

                        return 'Creating for another employee — their approval is added automatically.';
                    }),

                Forms\Components\Checkbox::make('show_inactive_employees')
                    ->label('Show inactive employees')
                    ->default(false)
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canSelectForOthers()),

                Forms\Components\Select::make('leave_request_type_id')
                    ->label('Type')
                    ->relationship('leaveRequestType', 'name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        if (LeaveRequest::typeUsesLeavePayTiming($state)) {
                            $set('payment_timing', LeavePaymentTiming::WithSalary->value);

                            return;
                        }

                        $set('payment_timing', null);
                    })
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Placeholder::make('parental_leave_balance')
                    ->label('Tėvadienis / Mamadienis balance')
                    ->content(function (Get $get, ?LeaveRequest $record): string {
                        $typeId = (int) ($get('leave_request_type_id') ?? 0);
                        $type = $typeId > 0 ? LeaveRequestType::query()->find($typeId) : null;

                        if (! ParentalLeaveCalculator::isParentalType($type)) {
                            return '—';
                        }

                        $employeeId = (int) ($get('employee_id') ?? 0);
                        $employee = $employeeId > 0
                            ? Employee::query()->with('children')->find($employeeId)
                            : null;

                        if ($employee === null) {
                            return 'Select an employee to see entitlement.';
                        }

                        $asOf = filled($get('date_from'))
                            ? (string) $get('date_from')
                            : Carbon::today()->toDateString();

                        $balance = ParentalLeaveCalculator::calculate(
                            $employee,
                            $asOf,
                            $record?->getKey() ? (int) $record->getKey() : null,
                        );

                        if (! $balance['ok']) {
                            return (string) $balance['message'];
                        }

                        return sprintf(
                            '%s | Children under 12: %d%s | Period %s (%s – %s): %.0f entitled, %.0f used, %.0f available.',
                            $balance['rule_label'],
                            $balance['children_under_12'],
                            $balance['children_disabled_under_18'] > 0
                                ? ', disabled under 18: '.$balance['children_disabled_under_18']
                                : '',
                            $balance['period_label'],
                            $balance['period_from'],
                            $balance['period_to'],
                            $balance['entitlement_days'],
                            $balance['used_days'],
                            $balance['available_days'],
                        );
                    })
                    ->visible(function (Get $get): bool {
                        $typeId = (int) ($get('leave_request_type_id') ?? 0);
                        if ($typeId <= 0) {
                            return false;
                        }

                        $type = LeaveRequestType::query()->find($typeId);

                        return ParentalLeaveCalculator::isParentalType($type);
                    })
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('annual_leave_balance')
                    ->label('Annual leave balance')
                    ->content(function (Get $get): string {
                        $employeeId = (int) ($get('employee_id') ?? 0);
                        $employee = $employeeId > 0 ? Employee::query()->find($employeeId) : null;

                        if (! $employee instanceof Employee) {
                            return 'Select an employee to see the balance.';
                        }

                        $asOf = filled($get('date_from'))
                            ? (string) $get('date_from')
                            : null;

                        return AnnualLeaveBalance::summary($employee, $asOf);
                    })
                    ->visible(function (Get $get): bool {
                        $typeId = (int) ($get('leave_request_type_id') ?? 0);
                        if ($typeId <= 0) {
                            return false;
                        }

                        $type = LeaveRequestType::query()->find($typeId);

                        return $type instanceof LeaveRequestType && AnnualLeaveBalance::isAnnualType($type);
                    })
                    ->columnSpanFull(),

                Forms\Components\DatePicker::make('date_from')
                    ->label('Date from')
                    ->required()
                    ->native(false)
                    ->live()
                    ->minDate(fn (Get $get, ?LeaveRequest $record): ?string => static::dateMinBound($get, $record))
                    ->maxDate(fn (Get $get): ?string => $get('date_to'))
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false)
                    ->helperText(fn (?LeaveRequest $record): ?string => ($record?->isLocked() ?? false)
                        ? 'Confirmed requests are locked. Use cancellation if needed.'
                        : 'Past dates are allowed while the request is not confirmed.'),

                Forms\Components\DatePicker::make('date_to')
                    ->label('Date to')
                    ->required()
                    ->native(false)
                    ->live()
                    ->minDate(function (Get $get, ?LeaveRequest $record): ?string {
                        $statusMin = static::dateMinBound($get, $record);
                        $from = $get('date_from');

                        if (filled($from) && filled($statusMin)) {
                            return max((string) $from, (string) $statusMin);
                        }

                        return filled($from) ? (string) $from : $statusMin;
                    })
                    ->rule('after_or_equal:date_from')
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false),

                Forms\Components\Select::make('payment_timing')
                    ->label('Leave pay')
                    ->options(LeavePaymentTiming::options())
                    ->default(LeavePaymentTiming::WithSalary->value)
                    ->required(fn (Get $get): bool => LeaveRequest::typeUsesLeavePayTiming($get('leave_request_type_id')))
                    ->native(false)
                    ->live()
                    ->visible(fn (Get $get): bool => LeaveRequest::typeUsesLeavePayTiming($get('leave_request_type_id')))
                    ->dehydrated(fn (Get $get): bool => LeaveRequest::typeUsesLeavePayTiming($get('leave_request_type_id')))
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false)
                    ->helperText('Only for annual leave (atostoginiai): paid before leave or together with salary.'),

                Forms\Components\Select::make('status')
                    ->label('Status')
                    ->options(LeaveRequestStatus::options())
                    ->default(LeaveRequestStatus::New->value)
                    ->required()
                    ->native(false)
                    ->disabled()
                    ->dehydrated(),

                Forms\Components\Select::make('confirmed_by')
                    ->label('Confirmed by')
                    ->options(fn (): array => LeaveRequestEmployeeSelection::confirmerOptions())
                    ->default(fn (): ?int => LeaveRequestEmployeeSelection::defaultConfirmerUserId())
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        $id = (int) ($value ?? 0);
                        if ($id <= 0) {
                            return null;
                        }

                        $options = LeaveRequestEmployeeSelection::confirmerOptions();

                        return $options[$id] ?? $options[(string) $id] ?? null;
                    })
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->placeholder('Select person')
                    ->required(fn (): bool => LeaveRequestEmployeeSelection::canChooseConfirmer())
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canChooseConfirmer())
                    ->dehydrated()
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false)
                    ->helperText('Defaults to the company manager. Options: admin, manager, accountant.'),

                Forms\Components\Select::make('extraApprovers')
                    ->label('Extra approvers')
                    ->relationship(
                        'extraApprovers',
                        'name',
                        function (Builder $query, Get $get): Builder {
                            $subjectUserId = LeaveRequestEmployeeSelection::subjectUserId(
                                (int) ($get('employee_id') ?? 0),
                            );

                            return $query
                                ->where(function (Builder $inner) use ($subjectUserId): void {
                                    $inner->role('admin');

                                    if ($subjectUserId !== null) {
                                        $inner->orWhere(
                                            $inner->getModel()->getQualifiedKeyName(),
                                            $subjectUserId,
                                        );
                                    }
                                })
                                ->orderBy('name')
                                ->orderBy('surname');
                        },
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (User $user): string => $user->fullName() !== ''
                            ? $user->fullName()
                            : (string) ($user->email ?? $user->getKey()),
                    )
                    ->multiple()
                    ->preload()
                    ->searchable(['name', 'surname', 'email'])
                    ->native(false)
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false)
                    ->helperText('Optional extra people who must also approve this leave. They are not involved in cancellation.')
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('extra_approver_status')
                    ->label('Extra approval status')
                    ->content(function (?LeaveRequest $record): string {
                        if ($record === null) {
                            return '—';
                        }

                        $record->loadMissing('extraApprovers');

                        if ($record->extraApprovers->isEmpty()) {
                            return 'No extra approvers.';
                        }

                        return $record->extraApprovers
                            ->map(function (User $approver): string {
                                $name = $approver->fullName() !== ''
                                    ? $approver->fullName()
                                    : (string) ($approver->email ?? $approver->getKey());
                                $done = filled($approver->pivot?->approved_at);

                                return $name.($done ? ' (approved)' : ' (pending)');
                            })
                            ->implode(', ');
                    })
                    ->visible(fn (?LeaveRequest $record): bool => $record !== null && $record->extraApprovers()->exists())
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('prasymas_document_link')
                    ->label('Prašymas')
                    ->content(function (?LeaveRequest $record): HtmlString|string {
                        if ($record === null || ! filled($record->document_id)) {
                            return 'Created when the leave request is saved.';
                        }

                        $document = $record->document;
                        if ($document === null) {
                            return '—';
                        }

                        return self::documentTableLink($document, 'Open Prašymas');
                    })
                    ->visible(fn (?LeaveRequest $record): bool => $record !== null),

                Forms\Components\Placeholder::make('isakymas_document_link')
                    ->label('Įsakymas')
                    ->content(function (?LeaveRequest $record): HtmlString|string {
                        if ($record === null) {
                            return '—';
                        }

                        if (! filled($record->order_document_id)) {
                            return $record->isConfirmed()
                                ? 'Not created yet (or creation failed — check logs).'
                                : 'Created automatically when the leave request is confirmed.';
                        }

                        $document = $record->orderDocument;
                        if ($document === null) {
                            return '—';
                        }

                        $link = self::documentTableLink($document, 'Open Įsakymas');
                        if ($document->flag_approved) {
                            return new HtmlString((string) $link.' <span class="text-gray-500">(approved)</span>');
                        }

                        return $link;
                    })
                    ->visible(fn (?LeaveRequest $record): bool => $record !== null)
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('vdu_calculation_document_link')
                    ->label('Average wage calculation')
                    ->content(function (?LeaveRequest $record): HtmlString|string {
                        if ($record === null) {
                            return '—';
                        }

                        if (! filled($record->payment_calculation_document_id)) {
                            return 'Created when Calculate is used (admin / manager / accountant).';
                        }

                        $document = $record->paymentCalculationDocument;
                        if ($document === null) {
                            return '—';
                        }

                        return self::documentTableLink($document, 'Open average wage calculation');
                    })
                    ->visible(fn (?LeaveRequest $record): bool => $record !== null
                        && LeaveRequestEmployeeSelection::canViewLeavePaymentAmounts())
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('comment')
                    ->rows(4)
                    ->columnSpanFull()
                    ->disabled(fn (?LeaveRequest $record): bool => $record?->isLocked() ?? false),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('employee.fullName')
                    ->label('Employee')
                    ->getStateUsing(fn (LeaveRequest $record): string => $record->employee?->fullName() ?? '—')
                    ->searchable(['employee.name', 'employee.surname'])
                    ->sortable(['employee.surname', 'employee.name']),

                Tables\Columns\TextColumn::make('date_from')
                    ->label('From')
                    ->date()
                    ->sortable(),

                Tables\Columns\TextColumn::make('date_to')
                    ->label('To')
                    ->date()
                    ->sortable(),

                Tables\Columns\TextColumn::make('payment_gross')
                    ->label('Payment (gross)')
                    ->money(Money::currency())
                    ->placeholder('—')
                    ->sortable()
                    ->weight('semibold')
                    ->toggleable(isToggledHiddenByDefault: false)
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canViewLeavePaymentAmounts()),

                Tables\Columns\TextColumn::make('payment_calculation_document_id')
                    ->label('Average wage')
                    ->getStateUsing(fn (LeaveRequest $record): HtmlString => self::documentTableLink(
                        $record->paymentCalculationDocument,
                        'Open',
                    ))
                    ->html()
                    ->toggleable()
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canViewLeavePaymentAmounts()),

                Tables\Columns\TextColumn::make('payment_timing')
                    ->label('Leave pay')
                    ->formatStateUsing(function (LeaveRequest $record, mixed $state): string {
                        if (! $record->usesLeavePayTiming()) {
                            return '—';
                        }

                        if ($state instanceof LeavePaymentTiming) {
                            return $state->label();
                        }

                        return LeavePaymentTiming::tryFrom((string) ($state ?? ''))?->label() ?? '—';
                    })
                    ->badge()
                    ->color(function (LeaveRequest $record, mixed $state): string {
                        if (! $record->usesLeavePayTiming()) {
                            return 'gray';
                        }

                        $timing = $state instanceof LeavePaymentTiming
                            ? $state
                            : LeavePaymentTiming::tryFrom((string) ($state ?? ''));

                        return match ($timing) {
                            LeavePaymentTiming::BeforeLeave => 'warning',
                            LeavePaymentTiming::WithSalary => 'gray',
                            default => 'gray',
                        };
                    })
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('leaveRequestType.name')
                    ->label('Type')
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (LeaveRequest $record): string => match ($record->status) {
                        LeaveRequestStatus::New => 'gray',
                        LeaveRequestStatus::Confirmed => 'success',
                        LeaveRequestStatus::CancellationPending => 'warning',
                        LeaveRequestStatus::Canceled => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?LeaveRequestStatus $state): string => $state?->label() ?? '—')
                    ->tooltip(function (LeaveRequest $record): ?string {
                        $user = $record->confirmedBy;

                        return ConfirmationTooltip::text($user instanceof User ? $user : null, $record->confirmed_at);
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('confirmedBy.fullName')
                    ->label('Confirmed by')
                    ->getStateUsing(fn (LeaveRequest $record): string => $record->confirmedBy?->fullName()
                        ?: (string) ($record->confirmedBy?->email ?? '—'))
                    ->toggleable(),

                Tables\Columns\TextColumn::make('confirmed_at')
                    ->label('Confirmed at')
                    ->dateTime()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('extra_approvers')
                    ->label('Extra approvers')
                    ->getStateUsing(fn (LeaveRequest $record): string => $record->extraApprovalSummary())
                    ->toggleable(),

                Tables\Columns\TextColumn::make('document_pdf')
                    ->label('Prašymas')
                    ->html()
                    ->getStateUsing(fn (LeaveRequest $record): HtmlString => self::documentTableLink(
                        $record->document,
                        'Prašymas',
                    )),

                Tables\Columns\TextColumn::make('order_document_pdf')
                    ->label('Įsakymas')
                    ->html()
                    ->getStateUsing(fn (LeaveRequest $record): HtmlString => self::documentTableLink(
                        $record->orderDocument,
                        'Įsakymas',
                    )),

                Tables\Columns\TextColumn::make('comment')
                    ->limit(50)
                    ->placeholder('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('date_from', 'desc')
            ->filters([
                Tables\Filters\Filter::make('from')
                    ->schema([
                        Forms\Components\DatePicker::make('from')
                            ->label('From')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = filled($data['from'] ?? null)
                            ? Carbon::parse((string) $data['from'])->toDateString()
                            : null;

                        return $query->when(
                            $from !== null,
                            fn (Builder $q): Builder => $q->whereDate('date_to', '>=', $from),
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        if (! filled($data['from'] ?? null)) {
                            return [];
                        }

                        return ['From '.Carbon::parse((string) $data['from'])->toDateString()];
                    }),
                Tables\Filters\Filter::make('until')
                    ->schema([
                        Forms\Components\DatePicker::make('until')
                            ->label('To')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $until = filled($data['until'] ?? null)
                            ? Carbon::parse((string) $data['until'])->toDateString()
                            : null;

                        return $query->when(
                            $until !== null,
                            fn (Builder $q): Builder => $q->whereDate('date_from', '<=', $until),
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        if (! filled($data['until'] ?? null)) {
                            return [];
                        }

                        return ['To '.Carbon::parse((string) $data['until'])->toDateString()];
                    }),
                Tables\Filters\SelectFilter::make('leave_request_type_id')
                    ->label('Type')
                    ->relationship(
                        'leaveRequestType',
                        'name',
                        fn (Builder $query): Builder => $query->orderBy('name'),
                    )
                    ->searchable()
                    ->preload(),
                Tables\Filters\SelectFilter::make('employee_id')
                    ->label('Employee')
                    ->relationship(
                        'employee',
                        'name',
                        fn (Builder $query) => $query->orderBy('surname')->orderBy('name'),
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Employee $employee): string => $employee->fullName(),
                    )
                    ->searchable()
                    ->preload(),
                Tables\Filters\SelectFilter::make('payment_timing')
                    ->label('Leave pay')
                    ->options(LeavePaymentTiming::options())
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canViewLeavePaymentAmounts()),
                Tables\Filters\SelectFilter::make('status')
                    ->options(LeaveRequestStatus::options()),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(3)
            ->deferFilters(false)
            ->recordActions([
                Action::make('viewCalendar')
                    ->label('Calendar')
                    ->icon('heroicon-m-calendar-days')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('View in calendar')
                    ->url(fn (LeaveRequest $record): string => AbsenceCalendar::urlForEmployee(
                        $record->employee_id,
                        $record->date_from,
                    ))
                    ->visible(fn (): bool => AbsenceCalendar::canAccess()),
                Action::make('regenerateLeaveDocuments')
                    ->label('Regenerate')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Recalculate payment and regenerate PDFs')
                    ->requiresConfirmation()
                    ->modalHeading('Regenerate leave documents')
                    ->modalDescription('Recalculate leave pay from the average wage and rebuild Prašymas / Įsakymas PDFs?')
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canRegenerateLeaveDocuments())
                    ->action(function (LeaveRequest $record, mixed $livewire): void {
                        $record = $record->fresh([
                            'employee',
                            'leaveRequestType',
                            'document',
                            'orderDocument',
                            'confirmedBy',
                            'paymentCalculationDocument',
                        ]);

                        if ($record === null) {
                            return;
                        }

                        $notes = [];
                        $paymentRecalculated = false;
                        $vduReportUpdated = false;
                        $isakymasRebuilt = false;

                        try {
                            $employee = $record->employee instanceof Employee ? $record->employee : null;
                            if (
                                $employee instanceof Employee
                                && filled($record->date_from)
                                && filled($record->date_to)
                            ) {
                                $result = LithuanianLeavePaymentCalculator::calculate(
                                    $employee,
                                    $record->date_from,
                                    $record->date_to,
                                    $record->leaveRequestType instanceof LeaveRequestType
                                        ? $record->leaveRequestType
                                        : null,
                                );

                                if ($result['ok']) {
                                    $gross = (float) $result['gross'];
                                    $record->forceFill(['payment_gross' => $gross])->save();
                                    $paymentRecalculated = true;
                                    $notes[] = 'Payment (gross): '.Money::format($gross);

                                    try {
                                        LeavePaymentCalculationDocumentGenerator::syncFor(
                                            $record->fresh([
                                                'employee',
                                                'leaveRequestType',
                                                'paymentCalculationDocument',
                                            ]) ?? $record,
                                            $result,
                                            auth()->user(),
                                        );
                                        $vduReportUpdated = true;
                                        $notes[] = 'Average wage calculation report updated.';
                                    } catch (\Throwable $exception) {
                                        report($exception);
                                        $notes[] = 'Average wage report failed: '.$exception->getMessage();
                                    }
                                } else {
                                    $notes[] = 'Payment not recalculated: '.$result['message'];
                                }
                            }

                            $record = $record->fresh([
                                'employee',
                                'leaveRequestType',
                                'document',
                                'orderDocument',
                                'confirmedBy',
                            ]) ?? $record;

                            LeaveRequestDocumentGenerator::syncFor($record, auth()->user());
                            $notes[] = 'Prašymas rebuilt.';

                            if ($record->isConfirmed() && filled($record->order_document_id)) {
                                LeaveRequestOrderDocumentGenerator::regenerateFor(
                                    $record->fresh([
                                        'employee',
                                        'leaveRequestType',
                                        'confirmedBy',
                                        'orderDocument.approvedBy',
                                        'orderDocument.documentType',
                                    ]) ?? $record,
                                );
                                $isakymasRebuilt = true;
                                $notes[] = 'Įsakymas rebuilt.';
                            }

                            $actor = auth()->user();
                            $actorName = $actor instanceof User ? trim($actor->fullName()) : '';
                            if ($actorName === '' && $actor instanceof User) {
                                $actorName = (string) $actor->email;
                            }

                            ActivityLogger::log(
                                'leave_request.documents_regenerated',
                                sprintf(
                                    '%s regenerated leave request #%s documents (%s)',
                                    $actorName !== '' ? $actorName : 'User',
                                    $record->getKey(),
                                    implode(' ', $notes),
                                ),
                                $record,
                                [
                                    'leave_request_id' => (int) $record->getKey(),
                                    'payment_gross' => $record->payment_gross,
                                    'notes' => $notes,
                                    'payment_recalculated' => $paymentRecalculated,
                                    'vdu_report_updated' => $vduReportUpdated,
                                    'prasymas_rebuilt' => true,
                                    'isakymas_rebuilt' => $isakymasRebuilt,
                                ],
                                userId: $actor instanceof User ? (int) $actor->getKey() : null,
                            );

                            if (is_object($livewire) && method_exists($livewire, 'resetTable')) {
                                $livewire->resetTable();
                            }

                            Notification::make()
                                ->title('Regenerated')
                                ->body(implode(' ', $notes))
                                ->success()
                                ->seconds(12)
                                ->send();
                        } catch (\Throwable $exception) {
                            report($exception);

                            Notification::make()
                                ->title('Could not regenerate')
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    })
                    ->successNotification(null),
                Action::make('confirmLeaveRequest')
                    ->label('Confirm')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Confirm leave request')
                    ->modalDescription(function (LeaveRequest $record): string {
                        $user = auth()->user();

                        if ($user?->isAdmin()
                            && filled($record->confirmed_by)
                            && (int) $record->confirmed_by !== (int) $user->getKey()
                        ) {
                            $record->loadMissing('confirmedBy');
                            $name = $record->confirmedBy?->fullName() ?: 'the designated confirmer';

                            return 'Confirm this leave request on behalf of '.$name.'? The action will be logged.';
                        }

                        return 'Mark this leave request as confirmed?';
                    })
                    ->visible(fn (LeaveRequest $record): bool => LeaveRequestConfirmer::canConfirm(
                        $record,
                        auth()->user(),
                    ))
                    ->action(function (LeaveRequest $record, mixed $livewire): void {
                        $user = auth()->user();
                        if (! $user instanceof User) {
                            return;
                        }

                        $onBehalf = $user->isAdmin()
                            && filled($record->confirmed_by)
                            && (int) $record->confirmed_by !== (int) $user->getKey();

                        if (! LeaveRequestConfirmer::confirm($record, $user)) {
                            Notification::make()
                                ->title('Could not confirm leave request')
                                ->danger()
                                ->send();

                            return;
                        }

                        $fresh = $record->fresh(['extraApprovers', 'orderDocument', 'confirmedBy']);

                        if (is_object($livewire) && method_exists($livewire, 'resetTable')) {
                            $livewire->resetTable();
                        }

                        Notification::make()
                            ->title($fresh?->isConfirmed()
                                ? ($onBehalf ? 'Confirmed on behalf of manager' : 'Leave request confirmed')
                                : 'Confirmation recorded')
                            ->body($fresh?->isConfirmed()
                                ? (filled($fresh->order_document_id)
                                    ? 'Įsakymas was created and auto-approved.'
                                    : 'Confirmed. Įsakymas could not be created — check logs.')
                                : 'Waiting for extra approvers.')
                            ->success()
                            ->send();
                    })
                    ->successNotification(null),

                Action::make('calculateLeavePayment')
                    ->label('Calculate')
                    ->icon('heroicon-o-calculator')
                    ->color('gray')
                    ->visible(fn (): bool => LeaveRequestEmployeeSelection::canViewLeavePaymentAmounts())
                    ->action(function (LeaveRequest $record, mixed $livewire): void {
                        $record->loadMissing(['employee', 'leaveRequestType']);

                        $employee = $record->employee;
                        if ($employee === null) {
                            Notification::make()
                                ->title('Employee is missing')
                                ->warning()
                                ->send();

                            return;
                        }

                        if (blank($record->date_from) || blank($record->date_to)) {
                            Notification::make()
                                ->title('Leave dates are missing')
                                ->warning()
                                ->send();

                            return;
                        }

                        $result = LithuanianLeavePaymentCalculator::calculate(
                            $employee,
                            $record->date_from,
                            $record->date_to,
                            $record->leaveRequestType,
                        );

                        if (! $result['ok']) {
                            Notification::make()
                                ->title('Could not calculate payment')
                                ->body($result['message'])
                                ->danger()
                                ->send();

                            return;
                        }

                        $gross = (float) $result['gross'];
                        $record->forceFill([
                            'payment_gross' => $gross,
                        ])->save();

                        $reportNote = '';
                        try {
                            $document = LeavePaymentCalculationDocumentGenerator::syncFor(
                                $record->fresh(['employee', 'leaveRequestType', 'paymentCalculationDocument']),
                                $result,
                                auth()->user(),
                            );
                            $url = $document->displayFileUrl()
                                ?: (filled($document->sharepoint_web_url) ? (string) $document->sharepoint_web_url : null)
                                ?: DocumentResource::getUrl('edit', ['record' => $document]);
                            $reportNote = filled($url)
                                ? 'Average wage report: '.$url
                                : 'Average wage report saved as document #'.$document->getKey().'.';
                        } catch (\Throwable $exception) {
                            $reportNote = 'Amount saved, but average wage report PDF failed: '.$exception->getMessage();
                        }

                        if (is_object($livewire) && method_exists($livewire, 'resetTable')) {
                            $livewire->resetTable();
                        }

                        Notification::make()
                            ->title(Money::format($gross))
                            ->body(trim(
                                'Payment (gross) updated in the list.'
                                .(filled($result['message'] ?? null) ? ' '.(string) $result['message'] : '')
                                .' '.$reportNote
                            ))
                            ->success()
                            ->seconds(15)
                            ->send();
                    })
                    ->successNotification(null),

                Action::make('generateIsakymas')
                    ->label('Generate Įsakymas')
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->visible(fn (LeaveRequest $record): bool => $record->isConfirmed()
                        && blank($record->order_document_id))
                    ->action(function (LeaveRequest $record): void {
                        $document = LeaveRequestConfirmer::ensureOrderDocument(
                            $record->fresh([
                                'confirmedBy',
                                'employee',
                                'leaveRequestType',
                                'document',
                                'orderDocument',
                            ]),
                        );

                        if ($document === null) {
                            Notification::make()
                                ->title('Could not create Įsakymas')
                                ->body('Check logs or SharePoint configuration, then try again.')
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Įsakymas created')
                            ->body('Document was generated'
                                .($document->flag_approved ? ' and auto-approved.' : '.'))
                            ->success()
                            ->send();
                    })
                    ->successNotification(null),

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
        return parent::getEloquentQuery()->with([
            'employee',
            'leaveRequestType',
            'confirmedBy',
            'document',
            'orderDocument',
            'paymentCalculationDocument',
            'extraApprovers',
        ]);
    }

    public static function documentTableLink(?Document $document, string $fallbackLabel): HtmlString
    {
        if (! $document instanceof Document) {
            return new HtmlString('<span class="text-gray-400">—</span>');
        }

        $url = $document->displayFileUrl()
            ?: (filled($document->sharepoint_web_url) ? (string) $document->sharepoint_web_url : null)
            ?: DocumentResource::getUrl('edit', ['record' => $document]);

        if (blank($url)) {
            return new HtmlString('<span class="text-gray-400">—</span>');
        }

        $isSharepoint = str_contains(strtolower((string) parse_url($url, PHP_URL_HOST)), 'sharepoint.');
        $label = $isSharepoint ? 'SharePoint' : $fallbackLabel;

        return new HtmlString(
            '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" '
            .'class="text-primary-600 underline dark:text-primary-400" '
            .'title="'.e($document->name ?: $fallbackLabel).'">'
            .e($label)
            .'</a>'
        );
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
            'index' => Pages\ListLeaveRequests::route('/'),
            'create' => Pages\CreateLeaveRequest::route('/create'),
            'edit' => Pages\EditLeaveRequest::route('/{record}/edit'),
        ];
    }

    protected static function isConfirmedStatus(Get $get): bool
    {
        $status = $get('status');

        return in_array($status, [
            LeaveRequestStatus::Confirmed->value,
            LeaveRequestStatus::CancellationPending->value,
            LeaveRequestStatus::Canceled->value,
        ], true);
    }

    protected static function dateMinBound(Get $get, ?LeaveRequest $record = null): ?string
    {
        if ($record?->isLocked() || static::isConfirmedStatus($get)) {
            return now()->toDateString();
        }

        return null;
    }
}
