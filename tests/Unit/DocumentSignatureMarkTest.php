<?php

namespace Tests\Unit;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentSigningStatus;
use App\Models\Document;
use App\Models\DocumentSigning;
use App\Models\DocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentSignatureMarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_dokobit_signing_is_awaiting_and_a_plain_document_is_unsigned(): void
    {
        $type = DocumentType::query()->create(['name' => 'Įsakymas']);
        $waiting = Document::query()->create([
            'document_date' => '2026-12-01',
            'name' => 'Waiting',
            'document_type_id' => $type->getKey(),
        ]);
        $plain = Document::query()->create([
            'document_date' => '2026-12-02',
            'name' => 'Plain',
            'document_type_id' => $type->getKey(),
        ]);

        DocumentSigning::query()->create([
            'document_id' => $waiting->getKey(),
            'name' => 'Dokobit',
            'status' => DocumentSigningStatus::Pending,
            'dokobit_token' => 'token-2',
        ]);

        $this->assertSame(DocumentSignatureMark::Awaiting, $waiting->fresh()?->signatureMark());
        $this->assertSame(DocumentSignatureMark::Unsigned, $plain->signatureMark());
    }
}
