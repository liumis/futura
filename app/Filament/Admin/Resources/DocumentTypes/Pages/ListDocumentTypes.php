<?php

namespace App\Filament\Admin\Resources\DocumentTypes\Pages;

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\DocumentTypeWorkflowMode;
use App\Filament\Admin\Concerns\HasDoubleClickCellEdit;
use App\Filament\Admin\Resources\DocumentTypes\DocumentTypeResource;
use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Models\DocumentType;
use Filament\Actions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class ListDocumentTypes extends ListRecords
{
    use HasDoubleClickCellEdit;

    protected static string $resource = DocumentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    protected function doubleClickCellEditRecord(string|int $key): ?Model
    {
        return DocumentType::query()->find($key);
    }

    /**
     * @return array<string, array{label: string, form: mixed, fill: \Closure, save: \Closure, can?: \Closure, description?: mixed}>
     */
    protected function doubleClickCellEditFields(): array
    {
        return [
            'name' => [
                'label' => 'Document type',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Document type')
                    ->required()
                    ->maxLength(255),
                'fill' => fn (DocumentType $record): string => (string) $record->name,
                'save' => function (DocumentType $record, mixed $value): void {
                    $name = (string) $this->doubleClickValidate($value, ['required', 'string', 'max:255']);
                    $record->update(['name' => $name]);
                },
            ],
            'periodical_signature_months' => [
                'label' => 'Revalidate in (months)',
                'description' => 'Leave empty for no periodical revalidation.',
                'form' => fn (): TextInput => TextInput::make('value')
                    ->label('Months')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->autofocus(),
                'fill' => fn (DocumentType $record): ?int => $record->periodical_signature_months !== null
                    ? (int) $record->periodical_signature_months
                    : null,
                'save' => function (DocumentType $record, mixed $value): void {
                    if ($value === null || $value === '') {
                        $record->update(['periodical_signature_months' => null]);

                        return;
                    }

                    $months = (int) $this->doubleClickValidate($value, ['required', 'integer', 'min:0']);
                    $record->update(['periodical_signature_months' => $months]);
                },
            ],
            'workflow_mode' => [
                'label' => 'Workflow',
                'description' => 'Signature or approval — not both.',
                'form' => fn (): Select => Select::make('value')
                    ->label('Workflow')
                    ->options(DocumentTypeWorkflowMode::options())
                    ->required()
                    ->native(false),
                'fill' => fn (DocumentType $record): string => $record->workflowMode()->value,
                'save' => function (DocumentType $record, mixed $value): void {
                    $mode = (string) $this->doubleClickValidate($value, [
                        'required',
                        'string',
                        Rule::in(array_column(DocumentTypeWorkflowMode::cases(), 'value')),
                    ]);
                    $record->applyWorkflowMode($mode);
                },
            ],
            'required_signers' => [
                'label' => 'People',
                'description' => 'Who must sign or approve for the selected workflow.',
                'form' => fn (): CheckboxList => CheckboxList::make('value')
                    ->label('Required people')
                    ->options(DocumentTypeRequiredSigner::options())
                    ->columns(1)
                    ->bulkToggleable(),
                'fill' => fn (DocumentType $record): array => array_values(array_unique(
                    array_map(
                        fn (DocumentTypeRequiredSigner $signer): string => $signer->value,
                        $record->requiredSignerEnums(),
                    ),
                )),
                'can' => fn (DocumentType $record): bool => $record->requiresAssignedPeople(),
                'save' => function (DocumentType $record, mixed $value): void {
                    $raw = is_array($value) ? $value : [];
                    if ($raw !== [] && ! array_is_list($raw)) {
                        $raw = array_keys(array_filter($raw));
                    }

                    $allowed = array_column(DocumentTypeRequiredSigner::cases(), 'value');
                    $normalized = [];

                    foreach ($raw as $signer) {
                        $key = (string) $this->doubleClickValidate($signer, [
                            'required',
                            'string',
                            Rule::in($allowed),
                        ]);
                        $normalized[$key] = $key;
                    }

                    $record->forceFill([
                        'required_signers' => $normalized === [] ? null : array_values($normalized),
                    ])->save();
                },
            ],
        ];
    }
}
