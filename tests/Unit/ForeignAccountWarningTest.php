<?php

namespace Tests\Unit;

use App\Enums\BankStatementDirection;
use App\Enums\CompanyBankAccountType;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Models\CompanyBankAccount;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ForeignAccountWarningTest extends TestCase
{
    use RefreshDatabase;

    public function test_warns_when_neither_side_is_my_company_account(): void
    {
        $this->seedFuturaAccounts();

        $transaction = $this->makeTransaction([
            'account_iban' => 'LT807044060008216886',
            'counterpart_iban' => 'LT123000000000000001',
            'counterpart_name' => 'Supplier UAB',
            'description' => 'Invoice 1',
        ]);

        $this->assertFalse($transaction->involvesMyCompanyAccount());
        $this->assertTrue($transaction->hasForeignAccountWarning());
        $this->assertStringContainsString('My Company', (string) $transaction->foreignAccountWarningMessage());
    }

    public function test_no_warning_when_statement_account_is_my_company(): void
    {
        $this->seedFuturaAccounts();

        $transaction = $this->makeTransaction([
            'account_iban' => 'LT117044090110985504',
            'counterpart_iban' => 'LT807044060008216886',
            'counterpart_name' => 'Vinilas, UAB',
            'description' => 'Customer payment',
        ]);

        $this->assertTrue($transaction->involvesMyCompanyAccount());
        $this->assertFalse($transaction->hasForeignAccountWarning());
    }

    public function test_no_warning_when_counterpart_is_my_company(): void
    {
        $this->seedFuturaAccounts();

        $transaction = $this->makeTransaction([
            'account_iban' => 'LT807044060008216886',
            'counterpart_iban' => 'LT357044090113587970',
            'counterpart_name' => 'Futura Textiles',
            'description' => 'Transfer in',
        ]);

        $this->assertTrue($transaction->involvesMyCompanyAccount());
        $this->assertFalse($transaction->hasForeignAccountWarning());
    }

    public function test_invoice_linked_to_foreign_statement_shows_warning(): void
    {
        $this->seedFuturaAccounts();
        $admin = User::factory()->create();
        $contact = Contact::query()->create([
            'company_name' => 'Supplier UAB',
            'company_id' => '111',
            'company_address' => 'Vilnius',
        ]);
        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-FOR-1',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 0,
            'sum_inc_vat' => 100,
        ]);

        $transaction = $this->makeTransaction([
            'account_iban' => 'LT807044060008216886',
            'counterpart_iban' => 'LT123000000000000001',
            'amount' => 100,
            'counterpart_name' => 'Supplier UAB',
            'description' => 'INV-FOR-1',
        ]);
        $transaction->update(['invoice_id' => $invoice->getKey()]);

        $this->assertTrue($invoice->fresh()->hasForeignAccountWarning());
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

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTransaction(array $overrides): BankStatementTransaction
    {
        $import = BankStatementImport::query()->create([
            'original_filename' => 'test.xml',
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);

        return BankStatementTransaction::query()->create(array_merge([
            'bank_statement_import_id' => $import->getKey(),
            'fingerprint' => bin2hex(random_bytes(16)),
            'month_key' => '2026-08',
            'booking_date' => '2026-08-03',
            'direction' => BankStatementDirection::Debit,
            'amount' => 50,
            'currency' => 'EUR',
        ], $overrides));
    }
}
