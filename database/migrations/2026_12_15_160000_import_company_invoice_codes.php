<?php

use App\Services\InvoiceCodeImporter;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $path = database_path('data/invoice_codes_company.txt');
        if (! is_file($path)) {
            return;
        }

        InvoiceCodeImporter::importCompanyFile($path);
    }

    public function down(): void
    {
        // Kept so later finance lines can still reference the accounts.
    }
};
