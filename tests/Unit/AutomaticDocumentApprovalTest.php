<?php

namespace Tests\Unit;

use App\Models\BankStatementImport;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\AutomaticDocumentApproval;
use App\Services\BankStatementDocumentGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AutomaticDocumentApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_imported_files_and_bank_statements_lose_an_unconfirmed_approved_flag(): void
    {
        $user = User::factory()->create();
        $other = DocumentType::query()->firstOrCreate(
            ['name' => 'Other'],
            ['signature_required' => true, 'approval_required' => false],
        );
        $other->forceFill(['signature_required' => true, 'approval_required' => false])->save();
        $bank = DocumentType::query()->firstOrCreate(
            ['name' => BankStatementDocumentGenerator::DOCUMENT_TYPE_NAME],
            ['signature_required' => true, 'approval_required' => false],
        );
        $bank->forceFill(['signature_required' => true, 'approval_required' => false])->save();

        $schedule = Document::query()->create([
            'document_date' => '2026-12-14',
            'name' => 'Nuolatiniai darbo grafikai — Futura',
            'document_type_id' => $other->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $user->getKey(),
            'approval_date' => '2026-12-14 10:00:00',
        ]);
        $statement = Document::query()->create([
            'document_date' => '2026-12-01',
            'name' => 'Bank statement — SEB — 2026-12',
            'document_type_id' => $bank->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $user->getKey(),
            'approval_date' => '2026-12-11 10:00:00',
        ]);
        $confirmed = Document::query()->create([
            'document_date' => '2026-12-14',
            'name' => 'Nuolatiniai darbo grafikai — Futura',
            'document_type_id' => $other->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $user->getKey(),
            'approval_date' => '2026-12-14 10:00:00',
            'confirmed_ip' => '127.0.0.1',
        ]);
        $payslip = Document::query()->create([
            'document_date' => '2026-12-01',
            'name' => 'Payslip',
            'document_type_id' => $other->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $user->getKey(),
            'approval_date' => '2026-12-01 10:00:00',
        ]);

        $this->assertSame(2, AutomaticDocumentApproval::clear());

        $this->assertFalse($schedule->fresh()->isApproved());
        $this->assertNull($schedule->fresh()->user_approved_id);
        $this->assertFalse($statement->fresh()->isApproved());
        $this->assertTrue($confirmed->fresh()->isApproved());
        $this->assertTrue($payslip->fresh()->isApproved());
    }

    public function test_syncing_a_bank_statement_does_not_mark_the_document_approved(): void
    {
        $user = User::factory()->create();
        $import = BankStatementImport::query()->create([
            'original_filename' => 'seb.xml',
            'content_hash' => hash('sha256', 'xml'),
            'bank_name' => 'SEB',
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/seb.xml',
            'sharepoint_item_id' => 'item-seb',
            'sharepoint_path' => 'bank-statements/2026/2026-12/13-seb.xml',
            'uploaded_by' => $user->getKey(),
        ]);

        $document = BankStatementDocumentGenerator::syncForImport($import, $user);

        $this->assertNotNull($document);
        $this->assertFalse($document->isApproved());
        $this->assertNull($document->user_approved_id);
        $this->assertSame($user->getKey(), $document->user_uploaded_id);
    }
}
