<?php

namespace App\Filament\Admin\Resources\Documents\Pages;

use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Concerns\ShowsRelatedDocuments;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Actions;
use App\Filament\Admin\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Livewire\Attributes\Url;

class ListDocuments extends ListRecords
{
    use HasDokobitSigningModal;
    use SelectsApprovingPersonsAfterStatus;
    use ShowsRelatedDocuments;

    protected static string $resource = DocumentResource::class;

    #[Url(as: 'author', except: '', history: true)]
    public string $authorId = '';

    #[Url(as: 'type', except: '', history: true)]
    public string $documentTypeId = '';

    #[Url(as: 'from', except: '', history: true)]
    public string $dateFrom = '';

    #[Url(as: 'until', except: '', history: true)]
    public string $dateUntil = '';

    #[Url(as: 'status', except: '', history: true)]
    public string $status = '';

    #[Url(as: 'file', except: '', history: true)]
    public string $file = '';

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getTabsContentComponent(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
            View::make('filament.admin.resources.documents.list-filters')
                ->viewData(fn (): array => [
                    'authors' => $this->authorFilterOptions(),
                    'types' => $this->typeFilterOptions(),
                    'statuses' => DocumentStatus::options(),
                ]),
            EmbeddedTable::make(),
            RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
        ]);
    }

    protected function getTableQuery(): Builder|Relation|null
    {
        $query = parent::getTableQuery();

        if (! $query instanceof Builder) {
            return $query;
        }

        if (ctype_digit($this->authorId)) {
            $query->where($query->getModel()->qualifyColumn('user_uploaded_id'), (int) $this->authorId);
        }

        if (ctype_digit($this->documentTypeId)) {
            $query->where($query->getModel()->qualifyColumn('document_type_id'), (int) $this->documentTypeId);
        }

        $from = $this->dateBoundary($this->dateFrom);
        $until = $this->dateBoundary($this->dateUntil);
        $dateColumn = $query->getModel()->qualifyColumn('document_date');

        if ($from !== null) {
            $query->whereDate($dateColumn, '>=', $from);
        }

        if ($until !== null) {
            $query->whereDate($dateColumn, '<=', $until);
        }

        $status = DocumentStatus::tryFrom($this->status);
        if ($status instanceof DocumentStatus) {
            $statusColumn = $query->getModel()->qualifyColumn('status');
            if ($status === DocumentStatus::New) {
                $query->where(function (Builder $statuses) use ($statusColumn): void {
                    $statuses
                        ->whereNull($statusColumn)
                        ->orWhere($statusColumn, '')
                        ->orWhere($statusColumn, DocumentStatus::New->value);
                });
            } else {
                $query->where($statusColumn, $status->value);
            }
        }

        if ($this->file === 'yes' || $this->file === 'no') {
            $model = $query->getModel();
            if ($model instanceof Document) {
                $matching = $this->file === 'yes'
                    ? Document::query()->withFiles()
                    : Document::query()->withoutFiles();

                $query->whereIn(
                    $model->getQualifiedKeyName(),
                    $matching->select($model->getQualifiedKeyName()),
                );
            }
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    public function authorFilterOptions(): array
    {
        $ids = Document::withTrashed()
            ->whereNotNull('user_uploaded_id')
            ->distinct()
            ->pluck('user_uploaded_id');

        return User::query()
            ->whereKey($ids)
            ->orderBy('name')
            ->orderBy('surname')
            ->get()
            ->mapWithKeys(fn (User $user): array => [
                (int) $user->getKey() => $user->fullName() !== '' ? $user->fullName() : (string) $user->email,
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function typeFilterOptions(): array
    {
        return DocumentType::query()
            ->withCount('documents')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (DocumentType $type): array => [
                (int) $type->getKey() => $type->name.' ('.(int) $type->documents_count.')',
            ])
            ->all();
    }

    private function dateBoundary(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
