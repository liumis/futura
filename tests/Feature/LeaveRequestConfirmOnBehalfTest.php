<?php

namespace Tests\Feature;

use App\Enums\LeaveRequestStatus;
use App\Models\ActivityLog;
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

class LeaveRequestConfirmOnBehalfTest extends TestCase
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
                'id' => 'item-confirm-1',
                'webUrl' => 'https://contoso.sharepoint.com/sites/docs/isakymas.pdf',
            ], 200),
        ]);
    }

    public function test_admin_can_confirm_on_behalf_of_manager_and_action_is_logged(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');

        $admin = User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'email' => 'admin-confirm-behalf@example.com',
        ]);
        $admin->assignRole('admin');

        $manager = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'manager-confirm-behalf@example.com',
        ]);
        $manager->assignRole('manager');

        $accountant = User::factory()->create(['email' => 'acct-no-confirm@example.com']);
        Role::findOrCreate('accountant', 'web');
        $accountant->assignRole('accountant');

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

        $this->assertTrue(LeaveRequestConfirmer::canConfirm($leave, $manager));
        $this->assertTrue(LeaveRequestConfirmer::canConfirm($leave, $admin));
        $this->assertFalse(LeaveRequestConfirmer::canConfirm($leave, $accountant));

        $this->actingAs($admin);
        $this->assertTrue(LeaveRequestConfirmer::confirm($leave, $admin));

        $leave->refresh();
        $this->assertSame(LeaveRequestStatus::Confirmed, $leave->status);
        $this->assertSame((int) $manager->getKey(), (int) $leave->confirmed_by);
        $this->assertNotNull($leave->confirmed_at);

        $log = ActivityLog::query()
            ->where('event_key', 'leave_request.confirmed_on_behalf')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame((int) $admin->getKey(), (int) $log->user_id);
        $this->assertSame((int) $manager->getKey(), (int) ($log->properties['on_behalf_of_user_id'] ?? 0));
    }
}
