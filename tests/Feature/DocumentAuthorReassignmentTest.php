<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\DocumentAuthorReassignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentAuthorReassignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_liudas_and_blank_authors_become_deividas_and_other_authors_stay(): void
    {
        $liudas = User::factory()->create(['name' => 'Liudas', 'surname' => 'Markevičius']);
        $deividas = User::factory()->create(['name' => 'Deividas', 'surname' => 'Arman']);
        $kristina = User::factory()->create(['name' => 'Kristina', 'surname' => 'Arman']);
        $type = DocumentType::query()->create(['name' => 'Contract']);

        $fromLiudas = $this->document($type->getKey(), $liudas->getKey(), 'Saved by Liudas');
        $blank = $this->document($type->getKey(), null, 'No author');
        $fromKristina = $this->document($type->getKey(), $kristina->getKey(), 'Saved by Kristina');

        $updated = DocumentAuthorReassignment::toDeividasArman();

        $this->assertSame(2, $updated);
        $this->assertSame($deividas->getKey(), $fromLiudas->fresh()->user_uploaded_id);
        $this->assertSame($deividas->getKey(), $blank->fresh()->user_uploaded_id);
        $this->assertSame($kristina->getKey(), $fromKristina->fresh()->user_uploaded_id);
        $this->assertSame(0, DocumentAuthorReassignment::toDeividasArman());
    }

    private function document(int $typeId, ?int $authorId, string $name): Document
    {
        return Document::query()->create([
            'document_date' => '2026-03-01',
            'uploaded_on' => '2026-03-01',
            'name' => $name,
            'document_type_id' => $typeId,
            'user_uploaded_id' => $authorId,
        ]);
    }
}
