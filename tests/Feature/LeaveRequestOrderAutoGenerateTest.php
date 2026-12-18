<?php

namespace Tests\Feature;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\LeaveRequestConfirmer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeaveRequestOrderAutoGenerateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SharepointSetting::instance()->update([
            'is_enabled' => true,
            'tenant_id' => 'tenant',
            'client_id' => 'client',
            'client_secret' => 'secret',
            'site_id' => 'site-1',
            'drive_id' => 'drive-1',
            'site_url' => 'https://contoso.sharepoint.com/sites/docs',
            'root_folder_path' => 'SS Documents',
        ]);

        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'access_token' => 'token',
                'expires_in' => 3600,
            ], 200),
            'graph.microsoft.com/*' => Http::response([
                'id' => 'item-isakymas-1',
                'webUrl' => 'https://contoso.sharepoint.com/sites/docs/isakymas.pdf',
            ], 200),
        ]);
    }

    public function test_confirming_leave_request_auto_creates_isakymas(): void
    {
        Role::findOrCreate('manager', 'web');

        $manager = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'manager-isakymas@example.com',
        ]);
        $manager->assignRole('manager');

        $employee = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
        ]);

        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        $leave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-12-21',
            'date_to' => '2026-12-22',
            'status' => LeaveRequestStatus::New,
            'confirmed_by' => $manager->getKey(),
        ]);

        $this->assertTrue(LeaveRequestConfirmer::confirm($leave, $manager));

        $leave->refresh();

        $this->assertSame(LeaveRequestStatus::Confirmed, $leave->status);
        $this->assertNotNull($leave->order_document_id);
        $this->assertNotNull($leave->orderDocument);
        $this->assertStringContainsString('Įsakymas', (string) $leave->orderDocument->name);
        $this->assertTrue((bool) $leave->orderDocument->flag_approved);
    }

    public function test_already_confirmed_leave_without_order_gets_isakymas_on_finalize(): void
    {
        Role::findOrCreate('manager', 'web');

        $manager = User::factory()->create([
            'email' => 'manager-isakymas-retry@example.com',
        ]);
        $manager->assignRole('manager');

        $employee = Employee::query()->create([
            'name' => 'Ona',
            'surname' => 'Onaitė',
        ]);

        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        $leave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-12-28',
            'date_to' => '2026-12-29',
            'status' => LeaveRequestStatus::Confirmed,
            'confirmed_by' => $manager->getKey(),
            'confirmed_at' => now(),
            'order_document_id' => null,
        ]);

        LeaveRequestConfirmer::finalizeIfReady($leave);

        $leave->refresh();

        $this->assertNotNull($leave->order_document_id);
        $this->assertNotNull($leave->orderDocument);
    }
}
