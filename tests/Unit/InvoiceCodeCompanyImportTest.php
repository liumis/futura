<?php

namespace Tests\Unit;

use App\Models\InvoiceCode;
use App\Services\InvoiceCodeImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceCodeCompanyImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_chart_adds_the_accounts_missing_from_the_standard_plan(): void
    {
        $entries = InvoiceCodeImporter::parseAssigned(
            (string) file_get_contents(database_path('data/invoice_codes_company.txt')),
        );

        $this->assertCount(40, $entries);
        $byCode = [];
        foreach ($entries as $entry) {
            $byCode[$entry['code']] = $entry;
        }
        $this->assertSame('63', $byCode['63041']['parent']);
        $this->assertSame('204', $byCode['2040G']['parent']);
        $this->assertSame('Darbuotojų Sodra mokama darbdavio 2,49 proc.', $byCode['63042']['name']);
        $this->assertNull($byCode['0']['parent']);

        foreach (['63', '204', '2445', '6301'] as $code) {
            InvoiceCode::query()->create(['code' => $code, 'name' => $code]);
        }

        $result = InvoiceCodeImporter::importCompanyFile(database_path('data/invoice_codes_company.txt'));
        $this->assertSame(40, $result['created']);

        $sodra = InvoiceCode::query()->where('code', '63041')->first();
        $this->assertInstanceOf(InvoiceCode::class, $sodra);
        $this->assertSame('Darbuotojų Sodra mokama darbdavio 1,77 proc.', $sodra->name);
        $this->assertSame(
            InvoiceCode::query()->where('code', '63')->value('id'),
            $sodra->parent_id,
        );

        $goods = InvoiceCode::query()->where('code', '2040G')->first();
        $this->assertInstanceOf(InvoiceCode::class, $goods);
        $this->assertSame(
            InvoiceCode::query()->where('code', '204')->value('id'),
            $goods->parent_id,
        );

        $root = InvoiceCode::query()->where('code', '8')->first();
        $group = InvoiceCode::query()->where('code', '800')->first();
        $detail = InvoiceCode::query()->where('code', '8000')->first();
        $this->assertInstanceOf(InvoiceCode::class, $root);
        $this->assertInstanceOf(InvoiceCode::class, $group);
        $this->assertInstanceOf(InvoiceCode::class, $detail);
        $this->assertNull($root->parent_id);
        $this->assertSame($root->id, $group->parent_id);
        $this->assertSame($group->id, $detail->parent_id);

        $sodra->update(['name' => 'old']);
        $again = InvoiceCodeImporter::importCompanyFile(database_path('data/invoice_codes_company.txt'));
        $this->assertSame(0, $again['created']);
        $this->assertSame(40, $again['updated']);
        $this->assertSame(
            'Darbuotojų Sodra mokama darbdavio 1,77 proc.',
            $sodra->fresh()?->name,
        );
    }
}
