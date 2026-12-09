<?php

namespace App\Filament\Admin\Support;

use App\Filament\Admin\Pages\Invoices;
use App\Filament\Admin\Resources\Contacts\ContactResource;
use App\Models\Invoice;
use Filament\Tables\Columns\TextColumn;

final class ReportListLinks
{
    /**
     * @param  array<string, mixed>  $extraQuery
     */
    public static function invoiceUrl(Invoice|int $invoice, array $extraQuery = []): string
    {
        $id = $invoice instanceof Invoice ? (int) $invoice->getKey() : (int) $invoice;

        return Invoices::getUrl(array_merge([
            'edit_invoice' => $id,
        ], $extraQuery));
    }

    public static function contactUrl(?int $contactId): ?string
    {
        if ($contactId === null || $contactId <= 0) {
            return null;
        }

        return ContactResource::getUrl('edit', ['record' => $contactId]);
    }

    public static function linkInvoiceNumberColumn(TextColumn $column): TextColumn
    {
        return $column
            ->url(fn (Invoice $record): string => self::invoiceUrl($record))
            ->color('primary')
            ->extraAttributes(['class' => 'fi-report-list-link']);
    }

    public static function linkCompanyColumn(TextColumn $column): TextColumn
    {
        return $column
            ->url(fn (Invoice $record): ?string => self::contactUrl(
                filled($record->contact_id) ? (int) $record->contact_id : null
            ))
            ->color('primary')
            ->extraAttributes(['class' => 'fi-report-list-link']);
    }
}
