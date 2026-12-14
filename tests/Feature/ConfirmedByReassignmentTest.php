<?php

namespace Tests\Feature;

use App\Models\BusinessTripDailyAllowance;
use App\Models\BusinessTripRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\OvertimeRequest;
use App\Models\OvertimeRequestType;
use App\Models\User;
use App\Services\ConfirmedByReassignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConfirmedByReassignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_by_liudas_becomes_deividas_arman(): void
    {
        $liudas = User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'email' => 'liudas@example.com',
        ]);
        $deividas = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'info@example.com',
        ]);
        $other = User::factory()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'email' => 'kristina@example.com',
        ]);

        Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'deividas@example.com',
            'is_general_manager' => true,
        ]);
        $employee = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
        ]);

        $type = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        $liudasLeave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-08-26',
            'date_to' => '2026-08-28',
            'status' => 'confirmed',
            'confirmed_by' => $liudas->getKey(),
            'confirmed_at' => '2026-08-13 17:23:48',
        ]);
        $otherLeave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-06-02',
            'date_to' => '2026-06-21',
            'status' => 'confirmed',
            'confirmed_by' => $other->getKey(),
        ]);

        $allowance = BusinessTripDailyAllowance::query()->create([
            'list_number' => 1,
            'sort_order' => 1,
            'country' => 'Švedijos Karalystė',
            'daily_rate' => 70,
        ]);
        $trip = BusinessTripRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'business_trip_daily_allowance_id' => $allowance->getKey(),
            'country_name' => 'Švedijos Karalystė',
            'daily_rate' => 70,
            'date_from' => '2026-12-02',
            'date_to' => '2026-12-03',
            'confirmed_by' => $liudas->getKey(),
        ]);

        $overtimeType = OvertimeRequestType::query()->firstOrCreate(
            ['name' => 'Darbas poilsio dieną'],
            ['color' => '#0ea5e9'],
        );
        $overtime = OvertimeRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'date' => '2026-08-13',
            'hours' => 4,
            'overtime_request_type_id' => $overtimeType->getKey(),
            'status' => 'confirmed',
            'confirmed_by' => $liudas->getKey(),
        ]);

        $updated = ConfirmedByReassignment::reassignLiudasToGeneralManager();

        $this->assertSame(3, $updated);
        $this->assertSame((int) $deividas->getKey(), (int) $liudasLeave->refresh()->confirmed_by);
        $this->assertSame((int) $deividas->getKey(), (int) $trip->refresh()->confirmed_by);
        $this->assertSame((int) $deividas->getKey(), (int) $overtime->refresh()->confirmed_by);
        $this->assertSame((int) $other->getKey(), (int) $otherLeave->refresh()->confirmed_by);
        $this->assertSame(0, ConfirmedByReassignment::reassignLiudasToGeneralManager());
    }
}
