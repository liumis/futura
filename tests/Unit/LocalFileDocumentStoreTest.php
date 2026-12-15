<?php

namespace Tests\Unit;

use App\Models\Document;
use App\Models\User;
use App\Services\LocalFileDocumentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LocalFileDocumentStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_stores_work_schedule_workbook_once_without_approving_it(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create());

        $file = database_path('data/nuolatiniai-darbo-grafikai-futura.xlsx');
        $store = fn (): Document => LocalFileDocumentStore::store(
            $file,
            'Darbo grafikas',
            'Nuolatiniai darbo grafikai — Futura',
            '2026-12-14',
            'Nuolatiniai_darbo_grafikai_Futura.xlsx',
        );

        $document = $store();
        $again = $store();

        $this->assertSame($document->getKey(), $again->getKey());
        $this->assertSame(1, Document::query()->where('name', 'Nuolatiniai darbo grafikai — Futura')->count());
        $this->assertSame('Darbo grafikas', $document->documentType?->name);
        $this->assertFalse($document->isApproved());
        $this->assertNull($document->user_approved_id);
        $this->assertSame('2026-12-14', $document->document_date?->toDateString());
        Storage::disk('public')->assertExists('documents/imports/Nuolatiniai_darbo_grafikai_Futura.xlsx');
    }
}
