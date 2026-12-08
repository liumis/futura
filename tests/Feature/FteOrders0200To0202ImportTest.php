<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class FteOrders0200To0202ImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshot_file_is_present_and_well_formed(): void
    {
        $path = database_path('data/fte-orders-0200-0202.json');
        $this->assertTrue(File::exists($path), 'Snapshot JSON missing for prod migration.');

        /** @var array{invoice_count?: int, rows?: list<array<string, mixed>>} $payload */
        $payload = json_decode((string) File::get($path), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(3, $payload['invoice_count'] ?? null);
        $this->assertCount(3, $payload['rows'] ?? []);

        $byNumber = collect($payload['rows'])->keyBy('invoice_number');

        $this->assertSame('2026-12-03', $byNumber['FTE0200']['invoice_date'] ?? null);
        $this->assertSame('SVETMAR', $byNumber['FTE0200']['customer_code'] ?? null);
        $this->assertSame(7552.0, (float) ($byNumber['FTE0200']['sum_without_vat'] ?? 0));
        $this->assertCount(23, $byNumber['FTE0200']['lines'] ?? []);
        $this->assertSame(1050, (int) collect($byNumber['FTE0200']['lines'])->sum('meters'));

        $this->assertSame('2026-12-07', $byNumber['FTE0201']['invoice_date'] ?? null);
        $this->assertSame('VINILAS', $byNumber['FTE0201']['customer_code'] ?? null);
        $this->assertSame(960.0, (float) ($byNumber['FTE0201']['sum_without_vat'] ?? 0));
        $this->assertCount(5, $byNumber['FTE0201']['lines'] ?? []);

        $this->assertSame('FTE0202', $byNumber['FTE0202']['invoice_number'] ?? null);
        $this->assertSame(273.0, (float) ($byNumber['FTE0202']['sum_inc_vat'] ?? 0));
        $this->assertSame([], $byNumber['FTE0202']['lines'] ?? null);
    }
}