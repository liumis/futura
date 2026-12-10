<?php

namespace App\Filament\Admin\Concerns;

use App\Models\User;
use App\Services\StaffDirectMessageSender;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait SendsStaffDirectMessages
{
    public function sendDirectMessageAction(string $name = 'sendDirectMessage'): Action
    {
        return Action::make($name)
            ->label('Send message')
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->modalHeading('Send message')
            ->modalDescription('Staff only. Recipients who disabled direct messages will be skipped.')
            ->modalSubmitActionLabel('Send')
            ->visible(function (): bool {
                $user = auth()->user();

                return $user instanceof User && StaffDirectMessageSender::canSend($user);
            })
            ->form([
                Select::make('recipient_ids')
                    ->label('To')
                    ->options(fn (): array => StaffDirectMessageSender::recipientOptions(
                        auth()->user() instanceof User ? auth()->user() : null,
                    ))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->required()
                    ->native(false),
                Textarea::make('body')
                    ->label('Message')
                    ->required()
                    ->rows(4)
                    ->maxLength(5000)
                    ->autofocus(),
            ])
            ->action(function (array $data): void {
                $sender = auth()->user();
                if (! $sender instanceof User) {
                    return;
                }

                try {
                    $sent = StaffDirectMessageSender::send(
                        $sender,
                        is_array($data['recipient_ids'] ?? null) ? $data['recipient_ids'] : [],
                        (string) ($data['body'] ?? ''),
                    );
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('Could not send message')
                        ->body(collect($exception->errors())->flatten()->first() ?: $exception->getMessage())
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title($sent === 0
                        ? 'No recipients received the message'
                        : ($sent === 1
                            ? 'Message sent to 1 person'
                            : 'Message sent to '.$sent.' people'))
                    ->body($sent === 0
                        ? 'They may have direct messages turned off.'
                        : null)
                    ->success()
                    ->send();
            });
    }
}
