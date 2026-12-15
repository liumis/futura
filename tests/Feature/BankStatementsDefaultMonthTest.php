<?php

namespace Tests\Feature;

use App\Enums\BankStatementDirection;
use App\Filament\Admin\Pages\BankStatements;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Models\User;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BankStatementsDefaultMonthTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_to_last_month_and_exposes_quick_options(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-28'));

        $this->actingAsAdmin();

        $import = BankStatementImport::query()->create([
            'original_filename' => 'sep.xml',
            'content_hash' => 'hash-sep-default',
            'uploaded_by' => auth()->id(),
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);

        BankStatementTransaction::query()->create([
            'bank_statement_import_id' => $import->id,
            'fingerprint' => 'sep-default-1',
            'month_key' => '2026-09',
            'booking_date' => '2026-09-15',
            'direction' => BankStatementDirection::Debit,
            'amount' => 12.34,
            'currency' => 'EUR',
            'account_iban' => 'LT121000011101001000',
            'counterpart_name' => 'Test Merchant',
            'description' => 'September payment',
        ]);

        $page = Livewire::test(BankStatements::class)
            ->assertOk()
            ->assertSet('filters.month', 'last')
            ->assertSee('September 2026')
            ->assertSee('12.34');

        $this->assertSame('2026-09', $page->instance()->defaultMonthKey());

        $transactionId = (int) BankStatementTransaction::query()->value('id');
        Livewire::test(BankStatements::class)
            ->call('updateBookingDate', $transactionId, '2026-11-20')
            ->assertOk();
        $this->assertSame('2026-11-20', optional(BankStatementTransaction::query()->find($transactionId)?->booking_date)?->format('Y-m-d'));
        $this->assertSame('2026-11', BankStatementTransaction::query()->find($transactionId)?->month_key);

        Livewire::test(BankStatements::class)
            ->call('updateCounterpart', $transactionId, 'DSV ROAD UAB')
            ->call('updateCounterpartIban', $transactionId, 'FI2316603001244048')
            ->call('updateDescription', $transactionId, '1048292')
            ->assertOk();
        $fresh = BankStatementTransaction::query()->find($transactionId);
        $this->assertSame('DSV ROAD UAB', $fresh?->counterpart_name);
        $this->assertSame('FI2316603001244048', $fresh?->counterpart_iban);
        $this->assertSame('1048292', $fresh?->description);

        $optionsMethod = new ReflectionMethod(BankStatements::class, 'monthFilterOptions');
        $optionsMethod->setAccessible(true);
        $options = $optionsMethod->invoke($page->instance());

        $this->assertSame(
            ['any', 'this', 'last'],
            array_slice(array_keys($options), 0, 3)
        );
        $this->assertSame('All months', $options['any']);
        $this->assertSame('This month', $options['this']);
        $this->assertSame('Last month', $options['last']);

        Carbon::setTestNow();
    }

    public function test_default_page_load_skips_link_matching(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-28'));

        $this->actingAsAdmin();

        $import = BankStatementImport::query()->create([
            'original_filename' => 'sep.xml',
            'content_hash' => 'hash-sep-no-match',
            'uploaded_by' => auth()->id(),
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);

        BankStatementTransaction::query()->create([
            'bank_statement_import_id' => $import->id,
            'fingerprint' => 'sep-no-match-1',
            'month_key' => '2026-09',
            'booking_date' => '2026-09-15',
            'direction' => BankStatementDirection::Credit,
            'amount' => 100,
            'currency' => 'EUR',
            'account_iban' => 'LT121000011101001000',
            'counterpart_name' => 'Customer UAB',
            'description' => 'INV-9999',
        ]);

        $page = Livewire::test(BankStatements::class)->assertOk();
        $groups = $page->instance()->getMonthGroups();
        $row = $groups->flatten(1)->first();

        $this->assertNotNull($row);
        $this->assertNull($row->suggestedInvoice);
        $this->assertNull($row->suggestedPayment);
        $this->assertNull($row->suggestedSalaryPayment);
        $this->assertNull($row->suggestedBusinessTrip);

        Carbon::setTestNow();
    }

    public function test_month_header_exposes_sharepoint_statement_links(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11'));

        $this->actingAsAdmin();

        $importA = BankStatementImport::query()->create([
            'original_filename' => 'seb-december.xml',
            'content_hash' => 'hash-dec-sp-a',
            'uploaded_by' => auth()->id(),
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/sites/docs/seb-december.xml',
            'account_iban' => 'LT121000011101001000',
            'opening_balance' => 100,
            'closing_balance' => 50,
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);

        $importB = BankStatementImport::query()->create([
            'original_filename' => 'swedbank-december.xml',
            'content_hash' => 'hash-dec-sp-b',
            'uploaded_by' => auth()->id(),
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/sites/docs/swedbank-december.xml',
            'account_iban' => 'LT121000011101001000',
            'opening_balance' => 200,
            'closing_balance' => 189,
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);

        $importLocal = BankStatementImport::query()->create([
            'original_filename' => 'local-only.xml',
            'content_hash' => 'hash-dec-sp-local',
            'uploaded_by' => auth()->id(),
            'sharepoint_web_url' => 'http://localhost/bank-statement-imports/1/file',
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);

        foreach ([$importA, $importB, $importLocal] as $index => $import) {
            BankStatementTransaction::query()->create([
                'bank_statement_import_id' => $import->id,
                'fingerprint' => 'dec-sp-'.$index,
                'month_key' => '2026-12',
                'booking_date' => '2026-12-0'.($index + 1),
                'direction' => BankStatementDirection::Debit,
                'amount' => 10 + $index,
                'currency' => 'EUR',
                'account_iban' => 'LT121000011101001000',
                'counterpart_name' => 'Merchant '.$index,
                'description' => 'December line '.$index,
            ]);
        }

        $page = Livewire::test(BankStatements::class)
            ->set('filters.month', 'this')
            ->assertOk()
            ->assertSee('December 2026')
            ->assertSee('seb-december.xml')
            ->assertSee('swedbank-december.xml')
            ->assertSee('https://contoso.sharepoint.com/sites/docs/seb-december.xml', false)
            ->assertSee('https://contoso.sharepoint.com/sites/docs/swedbank-december.xml', false)
            ->assertSee('Uploaded 2026-12-11')
            ->assertSee('Opening')
            ->assertSee('Closing')
            ->assertSee('Balance mismatch')
            ->assertSee('do not share the same opening or closing balance')
            ->assertDontSee('local-only.xml');

        $groups = $page->instance()->getMonthGroups();
        $links = $page->instance()->monthSharepointStatements($groups->get('2026-12'));

        $this->assertCount(2, $links);
        $this->assertSame('seb-december.xml', $links[0]['label']);
        $this->assertSame('https://contoso.sharepoint.com/sites/docs/seb-december.xml', $links[0]['url']);
        $this->assertSame('2026-12-11 00:00', $links[0]['uploaded_at']);
        $this->assertSame(100.0, $links[0]['opening']);
        $this->assertSame(50.0, $links[0]['closing']);
        $this->assertNotNull($links[0]['mismatch']);
        $this->assertStringContainsString('do not share the same', (string) $links[1]['mismatch']);

        Carbon::setTestNow();
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        $user = User::factory()->create(['email' => 'admin-bank-default-month@example.com']);
        $user->assignRole(User::ROLE_ADMIN);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        return $user;
    }
}
