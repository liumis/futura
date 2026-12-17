<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Notifications\DocumentExpirationNotification;
use App\Services\DocumentExpirationNotifier;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentExpirationNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin', 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_notifies_approvers_one_month_two_weeks_and_expired(): void
    {
        Notification::fake();
        Mail::fake();

        Carbon::setTestNow(Carbon::parse('2026-03-15 08:00:00'));

        $approver = User::factory()->create(['email' => 'approver@example.com']);
        $approver->assignRole('admin');
        $watcher = User::factory()->create(['email' => 'watcher@example.com']);
        $watcher->assignRole('admin');
        $pendingOnly = User::factory()->create(['email' => 'pending@example.com']);
        $pendingOnly->assignRole('admin');

        $type = DocumentType::query()->create(['name' => 'Policy']);

        $oneMonth = $this->makeDocument($type, 'One month doc', '2026-04-15', $approver, $watcher, $pendingOnly);
        $twoWeeks = $this->makeDocument($type, 'Two weeks doc', '2026-03-29', $approver, null, null);
        $expired = $this->makeDocument($type, 'Expired doc', '2026-03-14', $approver, null, null);

        $sent = DocumentExpirationNotifier::run();

        $this->assertSame(4, $sent);

        Notification::assertSentTo(
            $approver,
            DocumentExpirationNotification::class,
            fn (DocumentExpirationNotification $n): bool => $n->documentId === (int) $oneMonth->getKey()
                && $n->stage === DocumentExpirationNotifier::STAGE_ONE_MONTH,
        );
        Notification::assertSentTo(
            $watcher,
            DocumentExpirationNotification::class,
            fn (DocumentExpirationNotification $n): bool => $n->documentId === (int) $oneMonth->getKey()
                && $n->stage === DocumentExpirationNotifier::STAGE_ONE_MONTH,
        );
        Notification::assertNotSentTo($pendingOnly, DocumentExpirationNotification::class);

        Notification::assertSentTo(
            $approver,
            DocumentExpirationNotification::class,
            fn (DocumentExpirationNotification $n): bool => $n->documentId === (int) $twoWeeks->getKey()
                && $n->stage === DocumentExpirationNotifier::STAGE_TWO_WEEKS,
        );
        Notification::assertSentTo(
            $approver,
            DocumentExpirationNotification::class,
            fn (DocumentExpirationNotification $n): bool => $n->documentId === (int) $expired->getKey()
                && $n->stage === DocumentExpirationNotifier::STAGE_EXPIRED,
        );

        foreach (
            [
                [(int) $oneMonth->getKey(), DocumentExpirationNotifier::STAGE_ONE_MONTH],
                [(int) $twoWeeks->getKey(), DocumentExpirationNotifier::STAGE_TWO_WEEKS],
                [(int) $expired->getKey(), DocumentExpirationNotifier::STAGE_EXPIRED],
            ] as [$documentId, $stage]
        ) {
            $this->assertTrue(
                DB::table('document_expiration_notices')
                    ->where('document_id', $documentId)
                    ->where('stage', $stage)
                    ->exists(),
            );
        }

        $again = DocumentExpirationNotifier::run();
        $this->assertSame(0, $again);
    }

    public function test_skips_documents_without_approvers_or_watchers(): void
    {
        Notification::fake();
        Mail::fake();

        Carbon::setTestNow(Carbon::parse('2026-03-15 08:00:00'));

        $type = DocumentType::query()->create(['name' => 'Lonely']);
        Document::query()->create([
            'document_date' => '2026-01-01',
            'name' => 'No recipients',
            'document_type_id' => $type->getKey(),
            'valid_to' => '2026-04-15',
            'flag_approved' => false,
        ]);

        $this->assertSame(0, DocumentExpirationNotifier::run());
        Notification::assertNothingSent();
    }

    private function makeDocument(
        DocumentType $type,
        string $name,
        string $validTo,
        User $approver,
        ?User $watcher,
        ?User $pendingApprover,
    ): Document {
        $document = Document::query()->create([
            'document_date' => '2026-01-01',
            'name' => $name,
            'document_type_id' => $type->getKey(),
            'valid_to' => $validTo,
            'flag_approved' => true,
            'user_approved_id' => $approver->getKey(),
            'approval_date' => '2026-01-02 10:00:00',
        ]);

        $document->approvers()->syncWithoutDetaching([
            $approver->getKey() => [
                'approved_at' => '2026-01-02 10:00:00',
                'is_auto_approved' => false,
            ],
        ]);

        if ($pendingApprover instanceof User) {
            $document->approvers()->syncWithoutDetaching([
                $pendingApprover->getKey() => [
                    'approved_at' => null,
                    'is_auto_approved' => false,
                ],
            ]);
        }

        if ($watcher instanceof User) {
            $document->watchers()->syncWithoutDetaching([$watcher->getKey()]);
        }

        return $document->fresh(['watchers', 'approvers', 'approvedBy']);
    }
}
