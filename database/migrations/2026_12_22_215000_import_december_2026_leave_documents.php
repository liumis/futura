<?php

use App\Enums\DocumentStatus;
use App\Enums\LeavePaymentTiming;
use App\Enums\LeaveRequestStatus;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Models\WorkScheduleEntry;
use App\Services\DocumentBinaryStore;
use App\Services\DocumentTypeRequiredPeopleApplier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;

/**
 * December 2026 leave requests and signed Word orders.
 * Existing leave requests and documents are reused; nothing is duplicated.
 * Source files: database/data/atostogos/2026-12-18/
 */
return new class extends Migration
{
    private const ANNUAL = 'Kasmetinės atostogos';

    private const PARENT_DAY = 'Tėvadienis / Mamadienis';

    private const ORDER = 'Įsakymas';

    public function up(): void
    {
        if (app()->environment('testing') || ! User::query()->exists()) {
            return;
        }

        if (! SharepointSetting::instance()->isReady()) {
            throw new RuntimeException('SharePoint must be enabled and configured before importing leave documents.');
        }

        $dir = database_path('data/atostogos/2026-12-18');
        $actor = $this->actor();

        $order13 = $this->storeDocument(
            $dir.'/isakymas-nr-13.doc',
            self::ORDER,
            'Įsakymas Nr. 13 — Dėl kasmetinių atostogų',
            'Nr. 13 Įsakymas dėl kasmetinių atostogų 2026 12 18.doc',
            '2026-12-18',
            $actor,
            ['Nr. 13'],
        );
        $order14 = $this->storeDocument(
            $dir.'/isakymas-nr-14.doc',
            self::ORDER,
            'Įsakymas Nr. 14 — Dėl papildomos poilsio dienos suteikimo',
            'Nr. 14 Įsakymas dėl papildomos poilsio dienos 2026 12 18.doc',
            '2026-12-18',
            $actor,
            ['Nr. 14'],
        );

        $leaves = [
            [
                'name' => 'Deividas',
                'surname' => 'Arman',
                'type' => self::ANNUAL,
                'from' => '2026-12-21',
                'to' => '2026-12-31',
                'payment' => LeavePaymentTiming::WithSalary,
                'file' => 'prasymas-kasmetines-deividas-arman.doc',
                'original' => 'prašymas dėl kasmetinių atostogų Deividas Karman.doc',
                'document' => 'Prašymas — Kasmetinės atostogos — Deividas Arman',
                'order' => $order13,
            ],
            [
                'name' => 'Kristina',
                'surname' => 'Arman',
                'type' => self::ANNUAL,
                'from' => '2026-12-21',
                'to' => '2026-12-31',
                'payment' => LeavePaymentTiming::WithSalary,
                'file' => 'prasymas-kasmetines-kristina-arman.doc',
                'original' => 'prašymas dėl kasmetinių atostogų Kristina Karman.doc',
                'document' => 'Prašymas — Kasmetinės atostogos — Kristina Arman',
                'order' => $order13,
            ],
            [
                'name' => 'Žaneta',
                'surname' => 'Jocienė',
                'type' => self::ANNUAL,
                'from' => '2026-12-28',
                'to' => '2026-12-29',
                'payment' => LeavePaymentTiming::WithSalary,
                'file' => 'prasymas-kasmetines-zaneta-jociene.doc',
                'original' => 'prašymas dėl kasmetinių atostogų Žaneta Jocienė.doc',
                'document' => 'Prašymas — Kasmetinės atostogos — Žaneta Jocienė',
                'order' => $order13,
            ],
            [
                'name' => 'Žaneta',
                'surname' => 'Jocienė',
                'type' => self::PARENT_DAY,
                'from' => '2026-12-31',
                'to' => '2026-12-31',
                'payment' => null,
                'file' => 'prasymas-poilsio-zaneta-jociene.doc',
                'original' => 'prašymas dėl papildomos poilsio dienos Žaneta Jocienė.doc',
                'document' => 'Prašymas — Tėvadienis / Mamadienis — Žaneta Jocienė',
                'order' => $order14,
            ],
        ];

        foreach ($leaves as $row) {
            $this->importLeave($row, $actor);
        }
    }

    public function down(): void
    {
        // Irreversible data import.
    }

    /**
     * @param  array{name: string, surname: string, type: string, from: string, to: string, payment: LeavePaymentTiming|null, file: string, original: string, document: string, order: Document}  $row
     */
    private function importLeave(array $row, User $actor): void
    {
        $employee = Employee::query()
            ->where('name', $row['name'])
            ->where('surname', $row['surname'])
            ->first();
        $type = LeaveRequestType::query()->where('name', $row['type'])->first();
        if ($employee === null || $type === null) {
            return;
        }

        $leave = $this->existingLeave($employee, $type, $row['from'], $row['to']);
        $created = false;
        if ($leave === null) {
            $leave = new LeaveRequest;
            $leave->fill([
                'employee_id' => $employee->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => $row['from'],
                'date_to' => $row['to'],
                'comment' => 'Importuota iš 2026-12-18 prašymo ir įsakymo.',
                'payment_timing' => $row['payment'],
                'status' => LeaveRequestStatus::Confirmed,
                'confirmed_by' => $actor->getKey(),
                'confirmed_at' => Carbon::parse('2026-12-18')->startOfDay(),
            ])->save();
            $created = true;
        } elseif ($row['payment'] !== null && $leave->payment_timing === null) {
            $leave->forceFill(['payment_timing' => $row['payment']])->save();
        }

        $document = null;
        if (filled($leave->document_id)) {
            $document = Document::query()->find($leave->document_id);
        }
        $document ??= $this->findDocument(
            $row['type'],
            $row['document'],
            $row['original'],
            hash_file('sha256', database_path('data/atostogos/2026-12-18/'.$row['file'])) ?: '',
            $employee->fullName(),
        );
        $document ??= $this->storeDocument(
            database_path('data/atostogos/2026-12-18/'.$row['file']),
            $row['type'],
            $row['document'].' — '.$row['from'].($row['from'] === $row['to'] ? '' : '…'.$row['to']),
            $row['original'],
            '2026-12-18',
            $actor,
            [$employee->fullName()],
        );

        $payload = [];
        if (blank($leave->document_id)) {
            $payload['document_id'] = $document->getKey();
        }
        if (blank($leave->order_document_id)) {
            $payload['order_document_id'] = $row['order']->getKey();
        }
        if ($payload !== []) {
            $leave->forceFill($payload)->save();
        }

        if ($created) {
            WorkScheduleEntry::query()
                ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employee->getKey()))
                ->whereDate('work_date', '>=', $row['from'])
                ->whereDate('work_date', '<=', $row['to'])
                ->where('hours', '>', 0)
                ->update(['actual_hours' => 0]);
        }
    }

    private function existingLeave(Employee $employee, LeaveRequestType $type, string $from, string $to): ?LeaveRequest
    {
        return LeaveRequest::query()
            ->where('employee_id', $employee->getKey())
            ->where('leave_request_type_id', $type->getKey())
            ->where('status', '!=', LeaveRequestStatus::Canceled->value)
            ->whereDate('date_from', '<=', $to)
            ->whereDate('date_to', '>=', $from)
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  list<string>  $nameNeedles
     */
    private function storeDocument(
        string $path,
        string $typeName,
        string $documentName,
        string $fileName,
        string $documentDate,
        User $actor,
        array $nameNeedles,
    ): Document {
        $binary = is_file($path) ? (string) file_get_contents($path) : '';
        if ($binary === '') {
            throw new RuntimeException('Leave document file is missing: '.$path);
        }

        $hash = hash('sha256', $binary);
        $existing = $this->findDocument($typeName, $documentName, $fileName, $hash, $nameNeedles[0] ?? null);
        if ($existing instanceof Document) {
            return $existing;
        }

        $type = DocumentType::query()->firstOrCreate(
            ['name' => $typeName],
            ['group_by_year' => true],
        );

        $document = Document::query()->create([
            'document_date' => $documentDate,
            'uploaded_on' => $documentDate,
            'name' => $documentName,
            'document_type_id' => $type->getKey(),
            'file_path' => null,
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $actor->getKey(),
            'approval_date' => now(),
            'status' => DocumentStatus::ApprovedOutside,
            'content_hash' => $hash,
            'pdf_hash' => $hash,
        ]);

        DocumentTypeRequiredPeopleApplier::withoutApplying(
            fn (): array => DocumentBinaryStore::storeBinary(
                $document->fresh(['documentType']),
                $binary,
                $fileName,
            ),
        );

        return $document->fresh(['documentType']);
    }

    private function findDocument(
        string $typeName,
        string $documentName,
        string $fileName,
        string $hash,
        ?string $personName,
    ): ?Document {
        $typeId = DocumentType::query()->where('name', $typeName)->value('id');
        if ($typeId === null) {
            return null;
        }

        $query = Document::query()->where('document_type_id', $typeId);

        $byHash = (clone $query)->where('content_hash', $hash)->first();
        if ($byHash instanceof Document) {
            return $byHash;
        }

        $byName = (clone $query)->where('name', $documentName)->first();
        if ($byName instanceof Document) {
            return $byName;
        }

        $byFile = (clone $query)
            ->where(function ($inner) use ($fileName): void {
                $inner->where('sharepoint_path', 'like', '%'.$fileName)
                    ->orWhere('sharepoint_files', 'like', '%'.$fileName.'%');
            })
            ->first();
        if ($byFile instanceof Document) {
            return $byFile;
        }

        if ($personName === null || $personName === '') {
            return null;
        }

        return (clone $query)
            ->whereDate('document_date', '>=', '2026-12-18')
            ->whereDate('document_date', '<=', '2026-12-19')
            ->where('name', 'like', $documentName.'%')
            ->where('name', 'like', '%'.$personName.'%')
            ->orderBy('id')
            ->first();
    }

    private function actor(): User
    {
        $actor = User::query()
            ->where('name', 'Deividas')
            ->where('surname', 'Arman')
            ->first();

        if ($actor instanceof User) {
            return $actor;
        }

        $fallback = User::query()->orderBy('id')->first();
        if (! $fallback instanceof User) {
            throw new RuntimeException('No user is available to own the imported leave documents.');
        }

        return $fallback;
    }
};
