<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * Approval stamp title becomes "Patvirtinta / Approved".
 */
return new class extends Migration
{
    public function up(): void
    {
        DocumentTemplate::syncFromCatalog();

        $template = DocumentTemplate::query()
            ->where('key', DocumentTemplate::KEY_DOCUMENT_APPROVAL_CERTIFICATE)
            ->first();

        if (! $template instanceof DocumentTemplate) {
            return;
        }

        $fields = $template->fieldMap();
        $replacements = [
            'stamp_title_lt' => [
                'Dokumento patvirtinimas' => 'Patvirtinta',
                'Dokumentą patvirtino' => 'Patvirtinta',
            ],
            'stamp_title_en' => [
                'Document approval' => 'Approved',
                'Document approved' => 'Approved',
            ],
        ];

        foreach ($replacements as $field => $map) {
            $current = $fields[$field] ?? null;
            if (is_string($current) && isset($map[$current])) {
                $fields[$field] = $map[$current];
            }
        }

        $template->forceFill(['fields' => $fields])->save();
    }

    public function down(): void
    {
        // Stamp wording stays "Patvirtinta / Approved".
    }
};
