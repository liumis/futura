<?php

use App\Models\Shareholder;
use App\Models\User;
use App\Services\ShareholderCertificateDocumentService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sole shareholder certificate #002 (Mayur Uniquoters Corp).
 * Snapshot PDF: database/data/akciju-sertifikatas-002.pdf
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shareholders', function (Blueprint $table): void {
            if (! Schema::hasColumn('shareholders', 'certificate_issued_at')) {
                $table->date('certificate_issued_at')->nullable()->after('certificate_number');
            }
            if (! Schema::hasColumn('shareholders', 'shares_count')) {
                $table->unsignedInteger('shares_count')->nullable()->after('certificate_issued_at');
            }
            if (! Schema::hasColumn('shareholders', 'share_nominal_value')) {
                $table->decimal('share_nominal_value', 12, 2)->nullable()->after('shares_count');
            }
        });

        if (app()->environment('testing')) {
            return;
        }

        $pdf = database_path('data/akciju-sertifikatas-002.pdf');
        if (! is_file($pdf)) {
            return;
        }

        $shareholder = Shareholder::query()->orderBy('id')->first() ?? new Shareholder;

        $shareholder->fill([
            'name' => 'Mayur Uniquoters Corp',
            'company_code' => '47-2461500',
            'certificate_number' => '002',
            'certificate_issued_at' => '2024-10-01',
            'shares_count' => 100,
            'share_nominal_value' => 10,
            'shareholder_percentage' => 100,
        ])->save();

        $shareholder->makeSoleShareholder(deleteOthers: true);

        $actor = User::query()->role('admin')->orderBy('id')->first()
            ?? User::query()->orderBy('id')->first();

        ShareholderCertificateDocumentService::attachFromLocalPath(
            $shareholder->fresh(),
            $pdf,
            $actor,
            'Akcijų sertifikatas — Mayur Uniquoters Corp #002',
            '2024-10-01',
        );
    }

    public function down(): void
    {
        // Keep shareholder data and attached document — irreversible seed.
    }
};
