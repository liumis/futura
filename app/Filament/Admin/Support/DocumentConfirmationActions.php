<?php

namespace App\Filament\Admin\Support;

use App\Models\DocumentConfirmation;
use App\Services\DocumentConfirmationService;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class DocumentConfirmationActions
{
    /**
     * @return list<\Filament\Schemas\Components\Component|\Filament\Forms\Components\Component>
     */
    public static function confirmFormComponents(DocumentConfirmation $confirmation): array
    {
        return [
            Forms\Components\Placeholder::make('confirm_notice')
                ->label('')
                ->content('By confirming, you acknowledge that you have viewed and read this document.'),
        ];
    }

    public static function configureConfirmAction(Action $action): Action
    {
        return $action
            ->modalHeading('Confirm you have read this document')
            ->modalSubmitActionLabel('I have read it')
            ->form(fn (DocumentConfirmation $record): array => self::confirmFormComponents($record))
            ->action(function (DocumentConfirmation $record, array $data): void {
                try {
                    self::submitConfirmation($record, $data);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Cannot confirm')
                        ->body(collect($exception->errors())->flatten()->first() ?? 'Validation failed.')
                        ->danger()
                        ->send();

                    throw $exception;
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->title('Cannot confirm')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function submitConfirmation(DocumentConfirmation $record, array $data = []): void
    {
        app(DocumentConfirmationService::class)->confirm(
            $record,
            auth()->user(),
            request()->ip(),
        );

        Notification::make()
            ->title('Document confirmed')
            ->success()
            ->send();
    }

    /**
     * Configure confirm action on a document edit page (resolves pending confirmation from document).
     */
    public static function configureConfirmReadActionForDocument(Action $action): Action
    {
        return $action
            ->modalHeading('Confirm you have read this document')
            ->modalSubmitActionLabel('I have read it')
            ->form(function () use ($action): array {
                $livewire = $action->getLivewire();
                $document = $livewire->record ?? null;
                $user = auth()->user();

                if ($document === null || $user === null) {
                    return [];
                }

                $pending = app(DocumentConfirmationService::class)->pendingForUser($user, $document);

                return $pending === null
                    ? []
                    : self::confirmFormComponents($pending);
            })
            ->action(function (array $data) use ($action): void {
                $livewire = $action->getLivewire();
                $document = $livewire->record ?? null;
                $user = auth()->user();

                if ($document === null || $user === null) {
                    return;
                }

                $pending = app(DocumentConfirmationService::class)->pendingForUser($user, $document);

                if ($pending === null) {
                    return;
                }

                try {
                    self::submitConfirmation($pending, $data);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Cannot confirm')
                        ->body(collect($exception->errors())->flatten()->first() ?? 'Validation failed.')
                        ->danger()
                        ->send();

                    throw $exception;
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->title('Cannot confirm')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function attachmentUrl(DocumentConfirmation $confirmation): ?string
    {
        $path = $confirmation->attachment_path;

        if (blank($path) || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }
}
