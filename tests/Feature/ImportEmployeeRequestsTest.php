<?php

namespace Tests\Feature;

use App\Enums\EmployeeNpdType;
use App\Enums\EmployeeStatus;
use App\Models\Document;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeRequestImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportEmployeeRequestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_stores_requests_and_applies_the_salary_account(): void
    {
        Storage::fake('public');
        User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);

        $deividas = $this->employee('Deividas', 'Arman', 'LT69 7044 0600 0821 6890');
        $kristina = $this->employee('Kristina', 'Arman', 'LT117044090110985504');
        $zaneta = $this->employee('Žaneta', 'Jocienė', 'LT93 7300 0101 3295 3857');
        $loreta = $this->employee('Loreta', 'Arman', null);

        $migration = require database_path('migrations/2026_12_15_111500_import_employee_requests.php');
        $this->app['env'] = 'local';
        $migration->up();
        $migration->up();
        $this->app['env'] = 'testing';

        $this->assertSame(10, Document::query()->whereHas('documentType', fn ($query) => $query->where('name', EmployeeRequestImporter::REQUEST_TYPE))->count());
        $this->assertSame(1, Document::query()->whereHas('documentType', fn ($query) => $query->where('name', EmployeeRequestImporter::STAFFING_TYPE))->count());

        $deividas->refresh();
        $kristina->refresh();
        $zaneta->refresh();
        $loreta->refresh();

        $this->assertSame('LT69 7044 0600 0821 6890', $deividas->bank_account);
        $this->assertSame('LT22 7044 0001 7264 2245', $kristina->bank_account);
        $this->assertSame('LT93 7300 0101 3295 3857', $zaneta->bank_account);
        $this->assertSame(EmployeeNpdType::Standard, $deividas->npd_type);
        $this->assertSame(EmployeeNpdType::None, $kristina->npd_type);
        $this->assertSame(EmployeeNpdType::None, $zaneta->npd_type);
        $this->assertSame('2025-03-03', Carbon::parse($deividas->contract_start_date)->toDateString());
        $this->assertSame('2026-05-20', Carbon::parse($kristina->contract_start_date)->toDateString());
        $this->assertSame('2026-05-09', Carbon::parse($zaneta->contract_start_date)->toDateString());
        $this->assertSame('2025-03-03', Carbon::parse($loreta->contract_start_date)->toDateString());
        $this->assertSame('Ringuvos g. 30-2, Šiauliai, Lietuva', $deividas->address);
        $this->assertSame('Tilžės g. 171-54, Šiauliai, Lietuva', $loreta->address);
        $this->assertNull($kristina->address);

        $this->assertSame(3, $kristina->requestDocuments()->count());
        $this->assertSame(1, $loreta->requestDocuments()->count());
        $this->assertTrue($kristina->requestDocuments()->where('name', 'Prašymas dėl darbo užmokesčio mokėjimo — Kristina Arman')->exists());
    }

    private function employee(string $name, string $surname, ?string $bankAccount): Employee
    {
        return Employee::query()->create([
            'name' => $name,
            'surname' => $surname,
            'status' => EmployeeStatus::Active,
            'bank_account' => $bankAccount,
            'npd_type' => EmployeeNpdType::Standard,
        ]);
    }
}
