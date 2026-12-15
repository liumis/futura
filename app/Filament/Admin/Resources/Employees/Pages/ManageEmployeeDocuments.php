<?php

namespace App\Filament\Admin\Resources\Employees\Pages;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Filament\Admin\Support\EmployeeDocumentsList;
use App\Models\Document;
use App\Models\Employee;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ManageEmployeeDocuments extends Page implements HasTable
{
    use InteractsWithRecord;
    use InteractsWithTable;

    protected static string $resource = EmployeeResource::class;

    protected static ?string $navigationLabel = 'Documents';

    protected static ?string $breadcrumb = 'Documents';

    public ?string $previousUrl = null;

    /**
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        return EmployeeResource::canViewAny();
    }

    public static function shouldRegisterNavigation(array $parameters = []): bool
    {
        return false;
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->previousUrl = url()->previous();

        abort_unless(static::canAccess(['record' => $this->getRecord()]), 403);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Documents — '.$this->employee()->fullName();
    }

    /**
     * @return array<string>
     */
    public function getBreadcrumbs(): array
    {
        $employee = $this->employee();

        return [
            EmployeeResource::getUrl('index') => 'Employees',
            EmployeeResource::getUrl('edit', ['record' => $employee]) => $employee->fullName(),
            'Documents',
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->documentsQuery())
            ->columns([
                Tables\Columns\TextColumn::make('link_type')
                    ->label('Type')
                    ->state(fn (Document $record): string => $this->typeLabelFor($record)),
                Tables\Columns\TextColumn::make('document_date')
                    ->label('Date')
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Document')
                    ->wrap(),
                Tables\Columns\TextColumn::make('signature')
                    ->label('Signature')
                    ->badge()
                    ->state(fn (Document $record): string => $record->signatureMark()->label())
                    ->color(fn (Document $record): string => $record->signatureMark()->color()),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('link_type')
                    ->label('Type')
                    ->options(fn (): array => $this->typeOptions())
                    ->native(false)
                    ->query(function (Builder $query, array $data): void {
                        $value = $data['value'] ?? null;
                        if (! is_string($value) || $value === '') {
                            return;
                        }

                        $ids = [];
                        foreach ($this->rows() as $row) {
                            if ($row['type_label'] === $value) {
                                $ids[] = $row['document_id'];
                            }
                        }

                        $query->whereIn('id', $ids !== [] ? $ids : [0]);
                    }),
                Tables\Filters\Filter::make('document_date')
                    ->label('Date')
                    ->schema([
                        DatePicker::make('from')
                            ->label('From')
                            ->native(false),
                        DatePicker::make('until')
                            ->label('Until')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        if (blank($from) && blank($until)) {
                            return;
                        }

                        $column = $query->getModel()->qualifyColumn('document_date');

                        if (filled($from)) {
                            $query->whereDate($column, '>=', $from);
                        }

                        if (filled($until)) {
                            $query->whereDate($column, '<=', $until);
                        }
                    }),
            ], layout: FiltersLayout::AboveContent)
            ->filtersFormColumns(2)
            ->recordUrl(null)
            ->recordAction(null)
            ->recordActions([
                Action::make('open')
                    ->label('Open')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (Document $record): ?string => $record->displayFileUrl())
                    ->openUrlInNewTab()
                    ->visible(fn (Document $record): bool => filled($record->displayFileUrl())),
                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil-square')
                    ->url(fn (Document $record): string => DocumentResource::getUrl('edit', ['record' => $record])),
            ])
            ->defaultSort('document_date', 'desc')
            ->emptyStateHeading('No documents found for this employee');
    }

    private function employee(): Employee
    {
        $record = $this->getRecord();
        if (! $record instanceof Employee) {
            throw new \RuntimeException('Documents page requires an employee.');
        }

        return $record;
    }

    private function documentsQuery(): Builder
    {
        $ids = array_column($this->rows(), 'document_id');

        return Document::query()
            ->with(['documentSigning', 'contractSigning'])
            ->when(
                $ids === [],
                fn (Builder $query): Builder => $query->whereRaw('0 = 1'),
                fn (Builder $query): Builder => $query->whereIn('id', $ids),
            );
    }

    private function typeLabelFor(Document $document): string
    {
        foreach ($this->rows() as $row) {
            if ($row['document_id'] === (int) $document->getKey()) {
                return $row['type_label'];
            }
        }

        return 'Document';
    }

    /**
     * @return array<string, string>
     */
    private function typeOptions(): array
    {
        $options = [];

        foreach ($this->rows() as $row) {
            $options[$row['type_label']] = $row['type_label'];
        }

        asort($options);

        return $options;
    }

    /**
     * @return list<array{document_id: int, type_label: string, date: string, name: string, url: ?string}>
     */
    private function rows(): array
    {
        return EmployeeDocumentsList::rowsFor($this->employee());
    }
}
