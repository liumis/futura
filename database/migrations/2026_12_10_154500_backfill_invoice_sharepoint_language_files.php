<?php

use App\Models\Invoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Point sales invoices at already-uploaded LT/EN SharePoint PDFs
 * so Orders list links open SharePoint instead of /invoices/{id}/file.
 * Snapshot: database/data/invoice-sharepoint-backfill-2026-12-10.json
 * Idempotent: only fills invoices that still lack bilingual sharepoint_files.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('invoices')) {
            return;
        }

        $path = database_path('data/invoice-sharepoint-backfill-2026-12-10.json');
        if (! is_file($path)) {
            return;
        }

        $payload = json_decode((string) file_get_contents($path), true);
        if (! is_array($payload)) {
            return;
        }

        foreach ($payload as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = (int) ($row['id'] ?? 0);
            $files = $row['sharepoint_files'] ?? null;
            if ($id < 1 || ! is_array($files) || $files === []) {
                continue;
            }

            $invoice = Invoice::query()->find($id);
            if ($invoice === null) {
                continue;
            }

            if ($invoice->hasBilingualSalesPdfs()) {
                continue;
            }

            $number = trim((string) ($row['invoice_number'] ?? ''));
            if ($number !== '' && trim((string) ($invoice->invoice_number ?? '')) !== $number) {
                continue;
            }

            $invoice->forceFill([
                'sharepoint_web_url' => $row['sharepoint_web_url'] ?? $invoice->sharepoint_web_url,
                'sharepoint_item_id' => $row['sharepoint_item_id'] ?? $invoice->sharepoint_item_id,
                'sharepoint_path' => $row['sharepoint_path'] ?? $invoice->sharepoint_path,
                'file_name' => $row['file_name'] ?? $invoice->file_name,
                'sharepoint_files' => $files,
                'file_mime' => 'application/pdf',
                'pdf_path' => '',
                'file_content' => null,
            ])->save();
        }
    }

    public function down(): void
    {
        // Keep SharePoint links; safe to leave in place.
    }
};
