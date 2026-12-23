<?php

namespace Tests\Feature;

use App\Enums\LeaveRequestStatus;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\AnnualLeaveBalance;
use App\Services\DocumentApprover;
use App\Services\Impersonation;
use App\Services\LeaveRequestOrderDocumentGenerator;
use App\Services\LeaveRequestOrderPdfGenerator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ImpersonatedDocumentApprovalTest extends TestCase
{
    use RefreshDatabase;

    private string $pdf = '';

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');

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
    }

    public function test_approval_while_impersonating_belongs_to_the_impersonated_user(): void
    {
        [$admin, $deividas] = $this->accounts();
        $this->fakeSharepoint();

        $type = DocumentType::query()->create(['name' => 'Policy']);
        $document = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'Policy',
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => $admin->getKey(),
            'sharepoint_item_id' => 'policy-item',
            'sharepoint_path' => 'documents/Policy/policy.pdf',
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/sites/docs/policy.pdf',
            'sharepoint_files' => [[
                'name' => 'policy.pdf',
                'path' => 'documents/Policy/policy.pdf',
                'item_id' => 'policy-item',
                'web_url' => 'https://contoso.sharepoint.com/sites/docs/policy.pdf',
            ]],
            'flag_approved' => false,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        Impersonation::start($deividas);

        $approved = DocumentApprover::approve($document->fresh(['documentType']), $deividas, '127.0.0.1', 'test');

        $this->assertSame((int) $deividas->getKey(), (int) $approved->user_approved_id);
        $this->assertSame((int) $deividas->getKey(), (int) $approved->user_uploaded_id);
        $this->assertSame('Deividas Arman', $approved->approvedBy?->fullName());
        $this->assertSame('Deividas Arman', $approved->uploadedBy?->fullName());
    }

    public function test_regenerating_a_leave_order_while_signed_in_moves_ownership_and_approval(): void
    {
        [$admin, $deividas] = $this->accounts();
        $this->fakeSharepoint();

        Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'position' => 'Direktorius',
            'position_en' => 'Director',
            'is_general_manager' => true,
        ]);
        $employee = Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'position' => 'Vyr Buhalterė',
            'position_en' => 'Chief accountant',
        ]);
        $leaveType = LeaveRequestType::query()->where('timesheet_code', 'A')->first()
            ?? LeaveRequestType::query()->create([
                'name' => AnnualLeaveBalance::TYPE_NAME,
                'timesheet_code' => 'A',
            ]);
        $orderType = DocumentType::query()->create([
            'name' => 'Įsakymas',
            'approval_required' => true,
        ]);
        $order = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'Įsakymas Nr. 13 — Dėl kasmetinių atostogų',
            'document_type_id' => $orderType->getKey(),
            'user_uploaded_id' => $admin->getKey(),
            'user_approved_id' => $admin->getKey(),
            'flag_approved' => true,
            'sharepoint_item_id' => 'order-item',
            'sharepoint_path' => 'documents/Įsakymas/order.pdf',
            'sharepoint_files' => [[
                'name' => 'order.pdf',
                'path' => 'documents/Įsakymas/order.pdf',
                'item_id' => 'order-item',
                'web_url' => 'https://contoso.sharepoint.com/sites/docs/order.pdf',
            ]],
        ]);
        $leave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $leaveType->getKey(),
            'date_from' => '2026-12-28',
            'date_to' => '2026-12-29',
            'status' => LeaveRequestStatus::Confirmed,
            'confirmed_by' => $admin->getKey(),
            'confirmed_at' => '2026-12-18 08:00:00',
            'order_document_id' => $order->getKey(),
        ]);

        $this->actingAs($deividas);
        $regenerated = LeaveRequestOrderDocumentGenerator::regenerateFor(
            $leave->fresh(['employee', 'leaveRequestType', 'confirmedBy', 'orderDocument.approvedBy', 'orderDocument.documentType']),
        );

        $this->assertSame((int) $deividas->getKey(), (int) $regenerated->user_uploaded_id);
        $this->assertSame((int) $deividas->getKey(), (int) $regenerated->user_approved_id);

        $pdf = LeaveRequestOrderPdfGenerator::generate($leave->fresh(['employee', 'leaveRequestType', 'document', 'orderDocument']));
        $this->assertStringContainsString('/Image', $pdf);
        $parsed = (new Parser)->parseContent($pdf)->getText();
        $this->assertStringContainsString('DĖL KASMETINIŲ ATOSTOGŲ', $parsed);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function accounts(): array
    {
        $admin = User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'email' => 'admin-impersonation@example.com',
        ]);
        $admin->assignRole('admin');

        $deividas = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'deividas-impersonation@example.com',
        ]);
        $deividas->assignRole('manager');

        return [$admin, $deividas];
    }

    private function fakeSharepoint(): void
    {
        $this->pdf = LeaveRequestOrderPdfGenerator::generate($this->sampleLeave());

        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, 'login.microsoftonline.com')) {
                return Http::response([
                    'access_token' => 'token',
                    'expires_in' => 3600,
                ], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/content')) {
                return Http::response($this->pdf, 200, ['Content-Type' => 'application/pdf']);
            }

            return Http::response([
                'id' => 'item-approved-1',
                'webUrl' => 'https://contoso.sharepoint.com/sites/docs/approved.pdf',
            ], 200);
        });
    }

    private function sampleLeave(): LeaveRequest
    {
        $employee = Employee::query()->create([
            'name' => 'Sample',
            'surname' => 'Employee',
        ]);
        $type = LeaveRequestType::query()->where('timesheet_code', 'A')->first()
            ?? LeaveRequestType::query()->create([
                'name' => AnnualLeaveBalance::TYPE_NAME,
                'timesheet_code' => 'A',
            ]);

        return LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-12-28',
            'date_to' => '2026-12-29',
            'status' => LeaveRequestStatus::Confirmed,
            'confirmed_at' => '2026-12-18 08:00:00',
        ]);
    }
}
