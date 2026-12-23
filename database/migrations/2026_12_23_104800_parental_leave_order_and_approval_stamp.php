<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * Parental-day orders use the director's bilingual order wording.
 * The approval stamp title becomes "Dokumentą patvirtino / Document approved".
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
            'stamp_title_lt' => ['Dokumento patvirtinimas', 'Dokumentą patvirtino'],
            'stamp_title_en' => ['Document approval', 'Document approved'],
        ];

        foreach ($replacements as $field => [$from, $to]) {
            if (($fields[$field] ?? null) === $from) {
                $fields[$field] = $to;
            }
        }

        $template->forceFill(['fields' => $fields])->save();
    }

    public function down(): void
    {
        // Wording stays on the bilingual approval title and parental order fields.
    }
};
