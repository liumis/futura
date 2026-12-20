<?php

namespace App\Filament\Admin\Resources\Documents;

use App\Enums\SystemEmailType;
use App\Models\Document;
use App\Models\User;
use App\Services\EmployeeDocumentMailer;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

class DocumentEmailAction
{
    public static function make(): Action
    {
        return Action::make('email')
            ->label('Email')
            ->icon('heroicon-o-envelope')
            ->iconButton()
            ->tooltip(fn (Document $record): string => $record->hasStoredFile()
                ? 'Send email'
                : 'No file to attach')
            ->modalHeading(fn (Document $record): string => 'Send '.$record->name)
            ->modalDescription('The file is attached. The address, text, and result are stored in the email log and the activity log.')
            ->modalSubmitActionLabel('Send')
            ->visible(fn (Document $record): bool => ! $record->trashed())
            ->disabled(fn (Document $record): bool => ! $record->hasStoredFile())
            ->fillForm(fn (Document $record): array => [
                'email' => '',
                'body' => EmployeeDocumentMailer::defaultBody($record),
            ])
            ->form([
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255),
                Textarea::make('body')
                    ->label('Text')
                    ->required()
                    ->rows(8)
                    ->columnSpanFull(),
            ])
            ->action(function (Document $record, array $data): void {
                try {
                    EmployeeDocumentMailer::send(
                        $record,
                        (string) ($data['email'] ?? ''),
                        (string) ($data['body'] ?? ''),
                        auth()->user() instanceof User ? auth()->user() : null,
                        SystemEmailType::Document,
                    );
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title('Email was not sent')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title('Document sent')
                    ->body('Sent to '.($data['email'] ?? ''))
                    ->success()
                    ->send();
            });
    }
}
