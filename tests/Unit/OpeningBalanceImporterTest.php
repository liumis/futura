<?php

namespace Tests\Unit;

use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\InvoiceCode;
use App\Models\User;
use App\Services\OpeningBalanceImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class OpeningBalanceImporterTest extends TestCase
{
    use RefreshDatabase;

    public function test_parses_and_imports_balanced_opening_entry(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        CompanySetting::instance()->update([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Vilnius',
        ]);

        foreach (['2410', '4430', '3011'] as $code) {
            InvoiceCode::query()->create(['code' => $code, 'name' => $code]);
        }

        $result = OpeningBalanceImporter::importRows([
            ['code' => '2410', 'name' => 'Customers', 'amount' => 100.00],
            ['code' => '4430', 'name' => 'Suppliers', 'amount' => 60.00],
            ['code' => '3011', 'name' => 'Share capital', 'amount' => 40.00],
        ], '2026-03-31');

        $this->assertSame(3, $result['lines']);
        $this->assertEqualsWithDelta(100.0, $result['debit'], 0.001);
        $this->assertEqualsWithDelta(100.0, $result['credit'], 0.001);

        $invoice = Invoice::query()->findOrFail($result['invoice_id']);
        $this->assertSame('opening', $invoice->gl_generated_type);
        $this->assertSame('2026-03-31', $invoice->gl_generated_key);
        $this->assertTrue((bool) $invoice->is_own_account);
    }

    public function test_parse_balansas_text_recovers_wrapped_wage_line(): void
    {
        $text = <<<'TXT'
BALANSAS_01
2410 Pirkėjų skolų vertė 100,00
4430 Skolos tiekėjams už prekes ir paslaugas 100,00
6304 Darbuotojų darbo užmokestis ir su juo susijusios
sąnaudos
78 000,00
TXT;

        $rows = OpeningBalanceImporter::parseBalansasText($text);
        $byCode = collect($rows)->keyBy('code');
        $this->assertTrue($byCode->has('6304'));
        $this->assertEqualsWithDelta(78000.0, (float) $byCode['6304']['amount'], 0.001);
    }

    public function test_closed_balansas_pdf_parses_balanced_without_pl_fallbacks(): void
    {
        $text = (new Parser)
            ->parseFile(database_path('data/balansas-2026-03-31.pdf'))
            ->getText();

        $rows = OpeningBalanceImporter::parseBalansasText($text);
        $byCode = collect($rows)->keyBy('code');

        $this->assertFalse($byCode->has('6304'));
        $this->assertFalse($byCode->has('6306'));
        $this->assertEqualsWithDelta(-116549.24, (float) $byCode['3411']['amount'], 0.001);

        $debit = 0.0;
        $credit = 0.0;
        foreach ($rows as $row) {
            $sides = OpeningBalanceImporter::splitAmount($row['code'], $row['amount']);
            $debit += $sides['debit'];
            $credit += $sides['credit'];
        }

        $this->assertEqualsWithDelta(472921.43, $debit, 0.001);
        $this->assertEqualsWithDelta($debit, $credit, 0.001);
    }

    public function test_attach_source_document_stores_pdf_in_documents(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $this->actingAs($user);
        CompanySetting::instance()->update([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Vilnius',
        ]);
        InvoiceCode::query()->create(['code' => '2410', 'name' => '2410']);
        InvoiceCode::query()->create(['code' => '3011', 'name' => '3011']);

        $result = OpeningBalanceImporter::importRows([
            ['code' => '2410', 'name' => 'Customers', 'amount' => 10.00],
            ['code' => '3011', 'name' => 'Share capital', 'amount' => 10.00],
        ], '2026-03-31');

        $pdf = database_path('data/balansas-2026-03-31.pdf');
        $document = OpeningBalanceImporter::attachSourceDocument($result['invoice_id'], $pdf, '2026-03-31');
        $again = OpeningBalanceImporter::attachSourceDocument($result['invoice_id'], $pdf, '2026-03-31');

        $this->assertSame($document->getKey(), $again->getKey());
        $this->assertSame(1, Document::query()->where('name', 'Balansas 2026-03-31')->count());
        $this->assertSame('Balansas', $document->documentType?->name);
        $this->assertFalse($document->isApproved());
        Storage::disk('public')->assertExists('documents/imports/balansas-2026-03-31.pdf');
        $this->assertStringContainsString(
            'Document #'.$document->getKey(),
            (string) Invoice::query()->findOrFail($result['invoice_id'])->comment,
        );
    }
}
