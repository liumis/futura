<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class FteOrder0203ImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_file_is_present_and_well_formed(): void
    {
        $path = database_path('data/fte-orders-0203.json');
        $this->assertTrue(File::exists($path), 'Snapshot JSON missing for prod migration.');

        /** @var array{invoice_count?: int, rows?: list<array<string, mixed>>} $payload */
        $payload = json_decode((string) File::get($path), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $payload['invoice_count'] ?? null);
        $this->assertCount(1, $payload['rows'] ?? []);

        $row = $payload['rows'][0];
        $this->assertSame('FTE0203', $row['invoice_number'] ?? null);
        $this->assertSame('2026-12-08', $row['invoice_date'] ?? null);
        $this->assertSame('VINILAS', $row['customer_code'] ?? null);
        $this->assertSame(1161.0, (float) ($row['sum_without_vat'] ?? 0));
        $this->assertSame(243.81, (float) ($row['vat'] ?? 0));
        $this->assertSame(1404.81, (float) ($row['sum_inc_vat'] ?? 0));
        $this->assertCount(6, $row['lines'] ?? []);
        $this->assertSame(180, (int) collect($row['lines'])->sum('meters'));
        $this->assertSame(6, (int) collect($row['lines'])->sum('rolls'));
        $this->assertSame(
            [
                'AGNONA126SHARK30',
                'AGNONA127MOON30',
                'AGNONA132BLUE30',
                'AGNONA133NAUTIC30',
                'AGNONA135NAVY30',
                'ARGANO132SKYDIVER30',
            ],
            collect($row['lines'])->pluck('code')->all(),
        );
    }
}
