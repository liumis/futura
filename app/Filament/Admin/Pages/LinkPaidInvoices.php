<?php

namespace App\Filament\Admin\Pages;

use App\Models\Invoice;
use App\Services\BankStatements\BankStatementInvoiceMatcher;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class LinkPaidInvoices extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Link paid invoices';

    protected static ?string $slug = 'link-paid-invoices';

    protected string $view = 'filament.admin.pages.link-paid-invoices';

    public ?string $lastResult = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function token(): string
    {
        return substr(hash_hmac('sha256', 'link-paid-invoices', (string) config('app.key')), 0, 40);
    }

    public static function secretUrl(): string
    {
        return static::getUrl().'?key='.static::token();
    }

    public function mount(): void
    {
        $key = (string) request()->query('key', '');

        abort_unless($key !== '' && hash_equals(static::token(), $key), 404);
    }

    public function orphanPaidCount(): int
    {
        return Invoice::query()
            ->where('paid', true)
            ->whereDoesntHave('bankStatementTransactionLinks')
            ->whereDoesntHave('bankStatementTransactions')
            ->count();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('linkPaid')
                ->label('Link paid invoices')
                ->requiresConfirmation()
                ->modalHeading('Link paid invoices to bank payments?')
                ->modalDescription('Confident matches only: a paid invoice is linked when exactly one unlinked bank line fits. Ambiguous lines are left alone.')
                ->modalSubmitActionLabel('Link')
                ->action(function (): void {
                    @set_time_limit(300);

                    $linked = BankStatementInvoiceMatcher::autoLinkUnlinked();
                    $remaining = $this->orphanPaidCount();
                    $this->lastResult = $linked.' bank line(s) linked. '.$remaining.' paid invoice(s) still have no bank link.';

                    Notification::make()
                        ->title('Paid invoices linked')
                        ->body($this->lastResult)
                        ->success()
                        ->send();
                }),
        ];
    }
}
