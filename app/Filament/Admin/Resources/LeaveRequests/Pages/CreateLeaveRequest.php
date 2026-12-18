<?php

namespace App\Filament\Admin\Resources\LeaveRequests\Pages;

use App\Enums\LeavePaymentTiming;
use App\Enums\LeaveRequestStatus;
use App\Filament\Admin\Resources\LeaveRequests\LeaveRequestResource;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\LeaveRequestConfirmer;
use App\Services\LeaveRequestDocumentGenerator;
use App\Support\LeaveRequestEmployeeSelection;
use App\Support\ParentalLeaveRequestGuard;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateLeaveRequest extends CreateRecord
{
    protected static string $resource = LeaveRequestResource::class;

    protected function fillForm(): void
    {
        $this->callHook('beforeFill');

        $data = [
            'status' => LeaveRequestStatus::New->value,
            'confirmed_by' => LeaveRequestEmployeeSelection::defaultConfirmerUserId() ?? auth()->id(),
            'payment_timing' => LeavePaymentTiming::WithSalary->value,
        ];

        $ownEmployeeId = LeaveRequestEmployeeSelection::currentEmployeeId();
        $queryEmployeeId = (int) request()->query('employee_id');
        $canSelectOthers = LeaveRequestEmployeeSelection::canSelectForOthers();

        if ($queryEmployeeId > 0
            && Employee::query()->whereKey($queryEmployeeId)->exists()
            && ($canSelectOthers || $queryEmployeeId === (int) $ownEmployeeId)
        ) {
            $data['employee_id'] = $queryEmployeeId;
        } elseif ($ownEmployeeId !== null) {
            $data['employee_id'] = $ownEmployeeId;
        }

        $dateFrom = (string) request()->query('date_from', '');
        $dateTo = (string) request()->query('date_to', $dateFrom);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1) {
            $data['date_from'] = $dateFrom;
            $data['date_to'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1 ? $dateTo : $dateFrom;
        }

        $this->form->fill($data);

        $this->callHook('afterFill');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $resolved = LeaveRequestEmployeeSelection::resolveEmployeeIdForSave($data['employee_id'] ?? null);

        if ($resolved === null) {
            throw ValidationException::withMessages([
                'employee_id' => 'Your user is not linked to an employee record.',
            ]);
        }

        $data['employee_id'] = $resolved;

        if (! LeaveRequest::typeUsesLeavePayTiming($data['leave_request_type_id'] ?? null)) {
            $data['payment_timing'] = null;
        } elseif (blank($data['payment_timing'] ?? null)) {
            $data['payment_timing'] = LeavePaymentTiming::WithSalary->value;
        }

        $data['confirmed_by'] = LeaveRequestEmployeeSelection::resolveConfirmerUserId(
            $data['confirmed_by'] ?? null,
        );

        ParentalLeaveRequestGuard::assertAllowed($data);

        return LeaveRequestConfirmer::prepareFormData($data);
    }

    protected function afterCreate(): void
    {
        try {
            LeaveRequestDocumentGenerator::syncFor(
                $this->record->fresh(['employee', 'leaveRequestType', 'document']),
                auth()->user(),
            );

            Notification::make()
                ->title('Prašymas document created')
                ->body('A Lithuanian Prašymas PDF was generated and stored in Documents.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Leave request saved, but document failed')
                ->body($exception->getMessage())
                ->warning()
                ->send();
        }

        $leave = $this->record;
        if (! $leave instanceof LeaveRequest) {
            return;
        }

        $leave = $leave->fresh(['employee', 'extraApprovers']) ?? $leave;

        LeaveRequestEmployeeSelection::attachSubjectApprovalIfNeeded($leave);

        LeaveRequestConfirmer::afterPersist(
            leave: $leave->fresh(['extraApprovers']) ?? $leave,
            wasRecentlyCreated: true,
        );

        $leave = $this->record->fresh(['extraApprovers', 'orderDocument']);

        if ($leave?->isConfirmed()) {
            Notification::make()
                ->title('Leave request confirmed')
                ->body(filled($leave->order_document_id)
                    ? 'Įsakymas was created and auto-approved.'
                    : 'All required confirmations are complete.')
                ->success()
                ->send();

            return;
        }

        if ($leave?->confirmerHasConfirmed() && ! $leave->extraApprovalsComplete()) {
            Notification::make()
                ->title('Waiting for extra approvers')
                ->body('Your confirmation was recorded. Extra approvers were notified.')
                ->success()
                ->send();

            return;
        }

        if (filled($leave?->confirmed_by)) {
            Notification::make()
                ->title('Confirmation requested')
                ->body('Notifications were sent to the confirmer and extra approvers.')
                ->success()
                ->send();
        }
    }
}
