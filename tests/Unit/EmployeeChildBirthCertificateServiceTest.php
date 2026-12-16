<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Models\EmployeeChild;
use App\Services\EmployeeChildBirthCertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmployeeChildBirthCertificateServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_attach_requires_sharepoint(): void
    {
        Storage::fake('public');

        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);
        $child = EmployeeChild::query()->create([
            'employee_id' => $employee->getKey(),
            'birthdate' => '2022-07-01',
            'has_disability' => false,
        ]);

        $absolute = storage_path('framework/testing/birth-cert.pdf');
        if (! is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0777, true);
        }
        file_put_contents($absolute, '%PDF-1.4 birth certificate fixture');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SharePoint');

        try {
            EmployeeChildBirthCertificateService::attachFromLocalPath($child, $absolute);
        } finally {
            @unlink($absolute);
        }
    }
}
