<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Enums\SystemEmailType;
use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\EmailLog;
use App\Models\SystemSetting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentListEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_documents_list_emails_the_file_and_writes_email_and_activity_logs(): void
    {
        Mail::fake();
        Storage::fake('public');

        $admin = $this->admin();
        $type = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
        ]);
        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'uploaded_on' => '2026-12-20',
            'name' => 'Warehouse lease',
            'document_type_id' => $type->getKey(),
            'file_path' => 'documents/warehouse-lease.pdf',
        ]);
        Storage::disk('public')->put('documents/warehouse-lease.pdf', '%PDF-1.4 lease');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertTableActionVisible('email', $document)
            ->assertTableActionEnabled('email', $document)
            ->mountTableAction('email', $document)
            ->assertTableActionDataSet([
                'email' => '',
            ])
            ->setTableActionData([
                'email' => 'lawyer@example.com',
                'body' => 'Please find the attached lease.',
            ])
            ->callMountedTableAction()
            ->assertNotified();

        $emailLog = EmailLog::query()->latest('id')->first();
        $this->assertNotNull($emailLog);
        $this->assertSame(['lawyer@example.com'], $emailLog->to);
        $this->assertSame('Warehouse lease', $emailLog->subject);
        $this->assertStringContainsString('Please find the attached lease.', (string) $emailLog->body);
        $this->assertStringContainsString('warehouse-lease.pdf', (string) $emailLog->body);

        $activity = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::DocumentEmailed->value)
            ->latest('id')
            ->first();
        $this->assertNotNull($activity);
        $this->assertSame($document->getKey(), $activity->subject_id);
        $this->assertSame($admin->getKey(), $activity->user_id);
        $this->assertStringContainsString('lawyer@example.com', (string) $activity->description);
        $this->assertSame('sent', $activity->properties['status'] ?? null);
        $this->assertSame('lawyer@example.com', $activity->properties['to'] ?? null);
    }

    public function test_email_action_is_disabled_when_the_document_has_no_file(): void
    {
        $admin = $this->admin();
        $type = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
        ]);
        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'uploaded_on' => '2026-12-20',
            'name' => 'Draft without file',
            'document_type_id' => $type->getKey(),
        ]);

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertTableActionVisible('email', $document)
            ->assertTableActionDisabled('email', $document);
    }

    public function test_blocked_document_email_is_still_written_to_the_activity_log(): void
    {
        Mail::fake();
        Storage::fake('public');

        $admin = $this->admin();
        $toggles = SystemEmailType::defaultToggles();
        $toggles[SystemEmailType::Document->value] = false;
        SystemSetting::instance()->update(['email_toggles' => $toggles]);

        $type = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
        ]);
        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'uploaded_on' => '2026-12-20',
            'name' => 'Blocked lease',
            'document_type_id' => $type->getKey(),
            'file_path' => 'documents/blocked-lease.pdf',
        ]);
        Storage::disk('public')->put('documents/blocked-lease.pdf', '%PDF-1.4 blocked');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->mountTableAction('email', $document)
            ->setTableActionData([
                'email' => 'lawyer@example.com',
                'body' => 'Please find the attached lease.',
            ])
            ->callMountedTableAction()
            ->assertNotified();

        Mail::assertNothingSent();

        $activity = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::DocumentEmailed->value)
            ->latest('id')
            ->first();
        $this->assertNotNull($activity);
        $this->assertSame($document->getKey(), $activity->subject_id);
        $this->assertSame('blocked', $activity->properties['status'] ?? null);
        $this->assertStringContainsString('lawyer@example.com', (string) $activity->description);

        $emailLog = EmailLog::query()->latest('id')->first();
        $this->assertNotNull($emailLog);
        $this->assertSame(['lawyer@example.com'], $emailLog->to);
    }

    private function admin(): User
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['name' => 'Admin', 'surname' => 'User']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }
}
