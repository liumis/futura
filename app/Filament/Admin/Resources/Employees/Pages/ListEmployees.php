<?php

namespace App\Filament\Admin\Resources\Employees\Pages;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Filament\Admin\Resources\Pages\ListRecords;
use App\Models\Employee;
use Filament\Actions;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;

class ListEmployees extends ListRecords
{
    use HasDokobitSigningModal;
    use SelectsApprovingPersonsAfterStatus;

    protected static string $resource = EmployeeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function updateEmployeeEmail(int $employeeId, string $field, ?string $value): string|false|null
    {
        if (! in_array($field, ['email', 'company_email'], true)) {
            return false;
        }

        $employee = Employee::query()->find($employeeId);
        if (! $employee instanceof Employee || ! EmployeeResource::canEdit($employee)) {
            return false;
        }

        $value = filled($value) ? trim($value) : null;
        if ($value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            Notification::make()->title('Invalid email address')->body($value)->danger()->send();

            return false;
        }

        $employee->forceFill([$field => $value])->save();

        Notification::make()
            ->title(($field === 'email' ? 'Personal' : 'Company').' email saved')
            ->success()
            ->send();

        return $value;
    }

    protected function getTableQuery(): ?Builder
    {
        return parent::getTableQuery()
            ?->with(['user', 'employeeContracts.terminationDocument', 'leaveRequests.leaveRequestType'])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [EmployeeStatus::Active->value])
            ->orderBy('surname')
            ->orderBy('name');
    }

    protected function applyFiltersToTableQuery(Builder $query, bool $isResolvingRecord = false): Builder
    {
        $query = parent::applyFiltersToTableQuery($query, $isResolvingRecord);

        $showArchived = (bool) ($this->getTableFilterState('show_archived')['isActive'] ?? false);

        if (! $showArchived) {
            $query->where('status', EmployeeStatus::Active);
        }

        return $query;
    }
}
