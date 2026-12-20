<?php

namespace App\Filament\Admin\Resources\Employees\Pages;

use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Resources\EmployeeContracts\EmployeeContractEndAction;
use App\Filament\Admin\Resources\Employees\Concerns\SavesEmployeeChildBirthCertificates;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;

class EditEmployee extends EditRecord
{
    use HasDokobitSigningModal;
    use SavesEmployeeChildBirthCertificates;
    use SelectsApprovingPersonsAfterStatus;

    protected static string $resource = EmployeeResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->captureBirthCertificateUploads();

        if (empty($data['second_pillar_enrolled'])) {
            $data['second_pillar_enrolled'] = false;
            $data['second_pillar_rate'] = null;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $this->persistBirthCertificateUploads();
    }

    /**
     * @return array<int, Action>
     */
    protected function buildHeaderActions(): array
    {
        return [
            EmployeeResource::documentsAction()
                ->record($this->getRecord()),
            EmployeeContractEndAction::make()
                ->record($this->getRecord()),
            DeleteAction::make(),
        ];
    }
}
