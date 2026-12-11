<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Employees\Pages\ListEmployees;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeePositionBilingualTest extends TestCase
{
    use RefreshDatabase;

    public function test_position_label_combines_lt_and_en(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'position' => 'Direktorius',
            'position_en' => 'Director',
        ]);

        $this->assertSame('Direktorius / Director', $employee->positionLabel());
        $this->assertSame('Direktorius', $employee->positionLt());
        $this->assertSame('Director', $employee->positionEn());
    }

    public function test_position_label_falls_back_to_single_language(): void
    {
        $ltOnly = Employee::query()->create([
            'name' => 'A',
            'surname' => 'B',
            'position' => 'Direktorius',
            'position_en' => null,
        ]);
        $enOnly = Employee::query()->create([
            'name' => 'C',
            'surname' => 'D',
            'position' => null,
            'position_en' => 'Director',
        ]);

        $this->assertSame('Direktorius', $ltOnly->positionLabel());
        $this->assertSame('Director', $enOnly->positionLabel());
    }

    public function test_employees_list_shows_bilingual_position(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-emp-pos@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'position' => 'Vyriausiasis buhalteris',
            'position_en' => 'Chief accountant',
        ]);

        Livewire::test(ListEmployees::class)
            ->assertOk()
            ->assertSee('Vyriausiasis buhalteris / Chief accountant');
    }
}
