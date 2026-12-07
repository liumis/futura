<?php

namespace Tests\Unit;

use App\Enums\BankStatementDirection;
use App\Enums\CompanyBankAccountType;
use App\Exceptions\BankStatementForeignAccountException;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Models\CompanyBankAccount;
use App\Models\Document;
use App\Models\DocumentType;
use App\Services\BankStatements\BankStatementForeignImportCleaner;
use App\Services\BankStatements\BankStatementImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BankStatementForeignAccountImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_rejects_import_when_statement_iban_is_not_my_company(): void
    {
        $this->seedFuturaAccounts();

        $importer = app(BankStatementImporter::class);

        try {
            $importer->importXml($this->foreignCamtXml(), 'vinilas.xml');
            $this->fail('Expected foreign-account import to be rejected.');
        } catch (BankStatementForeignAccountException $exception) {
            $this->assertStringContainsString('My Company', $exception->getMessage());
            $this->assertStringContainsString('LT807044060008216886', $exception->getMessage());
        }

        $this->assertSame(0, BankStatementImport::query()->count());
        $this->assertSame(0, BankStatementTransaction::query()->count());
    }

    public function test_allows_import_when_statement_iban_is_my_company(): void
    {
        $this->seedFuturaAccounts();

        $result = app(BankStatementImporter::class)->importXml($this->futuraCamtXml(), 'futura.xml');

        $this->assertSame(1, $result['imported']);
        $this->assertSame('LT117044090110985504', $result['import']->account_iban);
        $this->assertSame(1, BankStatementTransaction::query()->count());
    }

    public function test_bulk_cleaner_deletes_foreign_imports_and_documents(): void
    {
        $this->seedFuturaAccounts();

        $type = DocumentType::query()->create(['name' => 'Banko išrašas', 'group_by_year' => true]);

        $foreignImport = BankStatementImport::query()->create([
            'original_filename' => 'vinilas.xml',
            'account_iban' => 'LT807044060008216886',
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
            'sharepoint_item_id' => 'sp-item-foreign',
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/vinilas.xml',
            'sharepoint_path' => 'bank-statements/2026/2026-08/vinilas.xml',
        ]);
        $document = Document::query()->create([
            'document_date' => '2026-08-01',
            'name' => 'Bank statement Vinilas',
            'document_type_id' => $type->getKey(),
            'sharepoint_item_id' => 'sp-item-foreign',
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/vinilas.xml',
            'sharepoint_path' => 'bank-statements/2026/2026-08/vinilas.xml',
            'flag_approved' => true,
        ]);
        $foreignImport->forceFill(['document_id' => $document->getKey()])->saveQuietly();

        BankStatementTransaction::query()->create([
            'bank_statement_import_id' => $foreignImport->getKey(),
            'fingerprint' => 'foreign-fp-1',
            'month_key' => '2026-08',
            'booking_date' => '2026-08-03',
            'direction' => BankStatementDirection::Debit,
            'amount' => 10,
            'currency' => 'EUR',
            'account_iban' => 'LT807044060008216886',
        ]);

        $ownImport = BankStatementImport::query()->create([
            'original_filename' => 'futura.xml',
            'account_iban' => 'LT117044090110985504',
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);
        BankStatementTransaction::query()->create([
            'bank_statement_import_id' => $ownImport->getKey(),
            'fingerprint' => 'own-fp-1',
            'month_key' => '2026-08',
            'booking_date' => '2026-08-04',
            'direction' => BankStatementDirection::Credit,
            'amount' => 20,
            'currency' => 'EUR',
            'account_iban' => 'LT117044090110985504',
        ]);

        $this->assertSame(1, BankStatementForeignImportCleaner::count());

        // Clear SharePoint ids so cleaner removes DB rows without calling Graph.
        $document->forceFill([
            'sharepoint_item_id' => null,
            'sharepoint_web_url' => null,
            'sharepoint_path' => null,
            'sharepoint_files' => null,
        ])->saveQuietly();
        $foreignImport->forceFill([
            'sharepoint_item_id' => null,
            'sharepoint_web_url' => null,
            'sharepoint_path' => null,
        ])->saveQuietly();

        $stats = BankStatementForeignImportCleaner::deleteAll();

        $this->assertSame(1, $stats['imports']);
        $this->assertSame(1, $stats['transactions']);
        $this->assertSame(1, $stats['documents']);
        $this->assertSame(0, BankStatementImport::query()->where('account_iban', 'LT807044060008216886')->count());
        $this->assertSame(1, BankStatementImport::query()->whereKey($ownImport->getKey())->count());
        $this->assertDatabaseMissing('documents', ['id' => $document->getKey()]);
    }

    private function seedFuturaAccounts(): void
    {
        foreach (CompanyBankAccount::futuraCoreAccountDefinitions() as $index => $account) {
            CompanyBankAccount::query()->updateOrCreate(
                ['iban' => $account['iban']],
                [
                    'statement_aliases' => $account['aliases'],
                    'bic' => 'CBVILT2X',
                    'bank_name' => 'SEB',
                    'name' => 'Futura '.$index,
                    'type' => CompanyBankAccountType::Other,
                    'is_active' => true,
                    'sort_order' => $index,
                ],
            );
        }
        CompanyBankAccount::ownAccountIdentifierMap(fresh: true);
    }

    private function foreignCamtXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">
  <BkToCstmrStmt>
    <GrpHdr><MsgId>MSG-VIN</MsgId></GrpHdr>
    <Stmt>
      <Id>STMT-VIN</Id>
      <Acct>
        <Id><IBAN>LT807044060008216886</IBAN></Id>
        <Ccy>EUR</Ccy>
        <Svcr><FinInstnId><BIC>CBVILT2X</BIC><Nm>SEB</Nm></FinInstnId></Svcr>
      </Acct>
      <Ntry>
        <Amt Ccy="EUR">12.00</Amt>
        <CdtDbtInd>DBIT</CdtDbtInd>
        <BookgDt><Dt>2026-08-03</Dt></BookgDt>
        <AcctSvcrRef>ASR-VIN-1</AcctSvcrRef>
        <NtryDtls><TxDtls>
          <RltdPties><Cdtr><Nm>Supplier UAB</Nm></Cdtr></RltdPties>
          <RmtInf><Ustrd>Rent</Ustrd></RmtInf>
        </TxDtls></NtryDtls>
      </Ntry>
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;
    }

    private function futuraCamtXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">
  <BkToCstmrStmt>
    <GrpHdr><MsgId>MSG-FT</MsgId></GrpHdr>
    <Stmt>
      <Id>STMT-FT</Id>
      <Acct>
        <Id><IBAN>LT117044090110985504</IBAN></Id>
        <Ccy>EUR</Ccy>
        <Svcr><FinInstnId><BIC>CBVILT2X</BIC><Nm>SEB</Nm></FinInstnId></Svcr>
      </Acct>
      <Ntry>
        <Amt Ccy="EUR">99.00</Amt>
        <CdtDbtInd>CRDT</CdtDbtInd>
        <BookgDt><Dt>2026-08-05</Dt></BookgDt>
        <AcctSvcrRef>ASR-FT-1</AcctSvcrRef>
        <NtryDtls><TxDtls>
          <RltdPties><Dbtr><Nm>Customer UAB</Nm></Dbtr></RltdPties>
          <RmtInf><Ustrd>Invoice 55</Ustrd></RmtInf>
        </TxDtls></NtryDtls>
      </Ntry>
    </Stmt>
  </BkToCstmrStmt>
</Document>
XML;
    }
}
