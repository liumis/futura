<?php

namespace App\Filament\Admin\Support;

use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\UserLoginSnapshot;
use Filament\Actions\Action;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportUserLoginSnapshotAction
{
    /**
     * @param  callable(): mixed  $record
     */
    public static function make(callable $record): Action
    {
        return Action::make('exportLoginSnapshot')
            ->label('Export login snapshot')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => auth()->user() instanceof User && auth()->user()->isAdmin())
            ->requiresConfirmation()
            ->modalHeading('Export login snapshot')
            ->modalDescription('Downloads this user login fields, including the password hash. The hash is not shown on screen. Keep the file private.')
            ->modalSubmitActionLabel('Download')
            ->action(function () use ($record): ?StreamedResponse {
                $user = $record();

                if (! $user instanceof User) {
                    return null;
                }

                $snapshot = UserLoginSnapshot::export($user);
                $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

                ActivityLogger::logReportDownloaded(
                    'User login snapshot',
                    'json',
                    $user,
                    [
                        'user_id' => $user->getKey(),
                        'email' => $user->email,
                    ],
                );

                return response()->streamDownload(
                    function () use ($json): void {
                        echo $json;
                    },
                    UserLoginSnapshot::filename($user),
                    ['Content-Type' => 'application/json'],
                );
            });
    }
}
