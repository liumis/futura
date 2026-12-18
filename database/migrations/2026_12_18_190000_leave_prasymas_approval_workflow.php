<?php

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\DocumentTypeWorkflowMode;
use App\Models\DocumentType;
use App\Support\LeaveRequestCatalog;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $people = [
            DocumentTypeRequiredSigner::Employee->value,
            DocumentTypeRequiredSigner::Manager->value,
        ];
        $flags = DocumentTypeWorkflowMode::Approval->toFlags();

        foreach (LeaveRequestCatalog::names() as $name) {
            $type = DocumentType::query()->firstOrCreate(
                ['name' => $name],
                ['group_by_year' => true],
            );

            $type->forceFill([
                ...$flags,
                'required_signers' => $people,
                'group_by_year' => true,
            ])->save();
        }
    }

    public function down(): void
    {
        // Keep approval workflow; do not revert production document types.
    }
};
