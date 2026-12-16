<?php

namespace Tests\Unit;

use App\Filament\Admin\Resources\LeaveRequests\LeaveRequestResource;
use App\Models\Document;
use App\Models\DocumentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveRequestDocumentLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_link_shows_dash_without_document(): void
    {
        $html = (string) LeaveRequestResource::documentTableLink(null, 'Prašymas');

        $this->assertStringContainsString('—', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_table_link_prefers_sharepoint_url(): void
    {
        $type = DocumentType::query()->create(['name' => 'Kasmetinės atostogos', 'group_by_year' => true]);
        $document = Document::query()->create([
            'document_date' => '2026-08-13',
            'name' => 'Prašymas — Kasmetinės atostogos — Deividas Arman',
            'document_type_id' => $type->getKey(),
            'sharepoint_web_url' => 'https://futuratextiles.sharepoint.com/sites/dvs/Shared%20Documents/prasymas.pdf',
        ]);

        $html = (string) LeaveRequestResource::documentTableLink($document, 'Prašymas');

        $this->assertStringContainsString('SharePoint', $html);
        $this->assertStringContainsString('futuratextiles.sharepoint.com', $html);
        $this->assertStringContainsString('target="_blank"', $html);
    }
}
