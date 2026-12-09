<?php

namespace Tests\Unit;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\Fr0600ReportDocumentGenerator;
use App\Services\ReportGeneratedDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportGeneratedDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_documents_for_type_and_flags_period_match(): void
    {
        $user = User::factory()->create();
        $type = Fr0600ReportDocumentGenerator::ensureDocumentTypeExists();

        $july = Document::query()->create([
            'document_date' => '2026-07-31',
            'name' => 'FR0600 deklaracija — 2026 liepa',
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => $user->getKey(),
            'flag_approved' => true,
        ]);

        $august = Document::query()->create([
            'document_date' => '2026-08-31',
            'name' => 'FR0600 deklaracija — 2026 rugpjūtis',
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => $user->getKey(),
            'flag_approved' => true,
        ]);

        Document::query()->create([
            'document_date' => '2026-08-31',
            'name' => 'Other type',
            'document_type_id' => DocumentType::query()->create(['name' => 'Other'])->getKey(),
            'user_uploaded_id' => $user->getKey(),
            'flag_approved' => true,
        ]);

        $rows = ReportGeneratedDocuments::list(
            Fr0600ReportDocumentGenerator::DOCUMENT_TYPE_NAME,
            Carbon::parse('2026-08-31'),
        );

        $this->assertCount(2, $rows);
        $this->assertSame((int) $august->getKey(), $rows[0]['id']);
        $this->assertTrue($rows[0]['is_period']);
        $this->assertSame((int) $july->getKey(), $rows[1]['id']);
        $this->assertFalse($rows[1]['is_period']);
        $this->assertStringContainsString('/documents/', $rows[0]['edit_url']);
    }

    public function test_empty_when_type_missing(): void
    {
        $rows = ReportGeneratedDocuments::list('Does not exist');

        $this->assertTrue($rows->isEmpty());
    }
}
