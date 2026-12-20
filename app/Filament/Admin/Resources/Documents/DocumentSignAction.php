<?php

namespace App\Filament\Admin\Resources\Documents;

use App\Models\Document;
use App\Models\User;
use App\Services\DocumentWorkflow;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Livewire\Component;

class DocumentSignAction
{
    public static function canUse(Document $record): bool
    {
        if (! auth()->user() instanceof User || $record->trashed()) {
            return false;
        }

        return $record->canManageApprovalOrSigningWorkflow()
            && ! $record->hasCompletedSignature();
    }

    public static function make(string $name = 'approvals'): Action
    {
        return Action::make($name)
            ->label('Approvals')
            ->icon('heroicon-o-user-plus')
            ->color('primary')
            ->modalHeading('Request approval')
            ->modalDescription('Choose people who must approve this document inside the system. You can add more approvers later.')
            ->modalSubmitActionLabel('Send request')
            ->modalWidth(Width::ThreeExtraLarge)
            ->visible(fn (Document $record): bool => ! $record->trashed() && auth()->user() instanceof User)
            ->disabled(fn (Document $record): bool => ! self::canUse($record))
            ->fillForm([
                DocumentApprovalForm::APPROVER_IDS => [],
            ])
            ->form(fn (): array => DocumentApprovalForm::approvalModalFormComponents())
            ->action(function (Document $record, array $data, Component $livewire) {
                $user = auth()->user();
                if (! $user instanceof User) {
                    return null;
                }

                try {
                    $result = DocumentWorkflow::start(
                        $record,
                        $user,
                        $data[DocumentApprovalForm::APPROVER_IDS] ?? [],
                    );
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Could not request approval')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return null;
                }

                Notification::make()
                    ->title('Approval requested')
                    ->body($result['document']->hasDocumentApprovers()
                        ? 'Approvers updated.'
                        : 'No approvers were added.')
                    ->success()
                    ->send();

                if (method_exists($livewire, 'resetTable')) {
                    $livewire->resetTable();
                }

                return null;
            });
    }
}
