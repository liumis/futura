<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VatRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VatRateCatalogMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_sync_remaps_clients_from_pvm4_to_pvm13(): void
    {
        $this->assertDatabaseHas('vat_rates', [
            'classificator' => 'PVM13',
            'description' => 'Į ES teikiamos prekės 0%',
        ]);
        $this->assertSame(15, VatRate::query()->count());

        $pvm4 = VatRate::query()->create([
            'classificator' => 'PVM4',
            'rate' => 0,
            'description' => 'legacy export',
        ]);
        VatRate::query()->create([
            'classificator' => 'PVM3',
            'rate' => 5,
            'description' => 'obsolete',
        ]);

        $client = User::factory()->create([
            'vat_rate_id' => $pvm4->id,
        ]);

        $migration = require database_path('migrations/2026_12_09_110000_sync_vat_rates_catalog_and_remap_pvm4_to_pvm13.php');
        $migration->up();

        $this->assertDatabaseMissing('vat_rates', ['classificator' => 'PVM4']);
        $this->assertDatabaseMissing('vat_rates', ['classificator' => 'PVM3']);
        $this->assertSame(15, VatRate::query()->count());

        $pvm13Id = (int) VatRate::query()->where('classificator', 'PVM13')->value('id');
        $this->assertSame($pvm13Id, (int) $client->fresh()->vat_rate_id);
    }
}
