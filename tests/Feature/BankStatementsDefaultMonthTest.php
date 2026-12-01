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
