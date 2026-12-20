<?php

namespace App\Filament\Admin\Resources\Documents;

use App\Filament\Admin\Support\DokobitSigningUi;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentDokobitSigner;
use App\Services\DocumentWorkflow;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Livewire\Component;

class DocumentSigningAction
{
    public static function canUse(Document $record): bool
    {
        if (! auth()->user() instanceof User || $record->trashed()) {
            return false;
        }

        if ($record->currentUserCanSign()) {
            return true;
        }

        return $record->canStartApprovalOrSigningWorkflow()
            && $record->hasStoredFile()
            && ! $record->isApproved();
    }

    public static function make(string $name = 'sign', bool $iconButton = true): Action
    {
        $action = Action::make($name)
            ->label('Sign')
            ->icon('heroicon-o-finger-print')
            ->color('info');

        if ($iconButton) {
            $action->iconButton()->tooltip('Sign');
        }

        return $action
            ->modalHeading(fn (Document $record): string => $record->awaitsDokobitSignature()
                ? 'Sign document'
                : 'Request signature')
            ->modalDescription(fn (Document $record): string => $record->awaitsDokobitSignature()
                ? 'Open Dokobit to complete your digital signature for "'.$record->name.'".'
                : 'Choose who must sign "'.$record->name.'" on Dokobit. External invitees get an email link.')
            ->modalSubmitActionLabel(fn (Document $record): string => $record->awaitsDokobitSignature()
                ? 'Sign'
                : 'Start signing')
            ->modalWidth(Width::ThreeExtraLarge)
            ->visible(fn (Document $record): bool => ! $record->trashed())
            ->disabled(fn (Document $record): bool => ! self::canUse($record))
            ->fillForm(function (Document $record): array {
                if ($record->awaitsDokobitSignature()) {
                    return [];
                }

                $select = DocumentDokobitSigner::signerSelectOptions(auth()->user() instanceof User ? auth()->user() : null);

                return [
                    DocumentApprovalForm::SIGNER_IDS => $select['defaults'],
                    DocumentApprovalForm::EXTERNAL_INVITEES => [],
                ];
            })
            ->form(function (Document $record): array {
                if ($record->awaitsDokobitSignature()) {
                    return [];
                }

                return DocumentApprovalForm::signingModalFormComponents();
            })
            ->action(function (Document $record, array $data, Component $livewire) {
                $user = auth()->user();
                if (! $user instanceof User) {
                    return null;
                }

                if ($record->awaitsDokobitSignature()) {
                    return DocumentResource::resumeDokobitSigning($record, $user, $livewire);
                }

                $signerIds = $data[DocumentApprovalForm::SIGNER_IDS] ?? [];
                $externalInvitees = $data[DocumentApprovalForm::EXTERNAL_INVITEES] ?? [];

                if ($signerIds === [] && $externalInvitees === []) {
                    $signerIds = [$user->getKey()];
                }

                try {
                    $result = DocumentWorkflow::start(
                        $record,
                        $user,
                        [],
                        $signerIds,
                        $externalInvitees,
                    );
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Could not start Dokobit signing')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return null;
                }

                $document = $result['document'];
                $signing = $result['signing'];
                $externalCount = $signing?->signers->where('is_external', true)->count() ?? 0;

                Notification::make()
                    ->title('Dokobit signing started')
                    ->body($externalCount > 0
                        ? $externalCount.' external invite email(s) sent.'
                        : 'Signers were asked to sign on Dokobit.')
                    ->success()
                    ->send();

                if (
                    $signing !== null
                    && $document->awaitsDokobitSignature()
                    && $signing->signerForUser($user)
                ) {
                    DokobitSigningUi::openForDocument($livewire, $document, $user);
                }

                if (method_exists($livewire, 'resetTable')) {
                    $livewire->resetTable();
                }

                return null;
            });
    }
}
